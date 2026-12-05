"""Multi-provider model-substitution router for MolaviSale.

Goal: no single model's quota can ever block pipeline work again. The router
unifies Google free-tier models (via catalog.google_quota.FreeGoogleRouter)
and Groq free-tier models (OpenAI-compatible chat API) behind one interface
with the same task names the pipeline already uses: ``extract``, ``match``,
``embed``.

Pool (free tiers only, no billing anywhere):
  Google: gemini-3.1-flash-lite, gemini-3.5-flash-lite,
          gemini-embedding-001 (embed only).
          gemma-4-26b was REMOVED 2026-12-05: it 404s for this project's
          Google key (probed 2026-11-30, confirmed twice in the
          2026-12-05 liveness test) and wasted a fallback step on every
          Google-lane exhaustion.
          gemini-2.5-flash is NOT in this pool: it is reserved for
          grounding (task 'market') only (owner decision 2026-12-01) —
          the only free model that grounds, and a grounding 429 blocks
          its whole shared budget bucket until reset.
          Indexed Google keys (G-01, G-02, ...; owner key-indexing plan
          2026-12-01): extra Google accounts, each with its own Secure
          Vault entry, serving extract/match only — 3.1-flash-lite,
          3.5-flash-lite, 3.6-flash, 4-hydrogen, then 3.8-flash, right
          after the workspace Google slots. Never 2.5-flash (new
          accounts do not get it), never grounding.
  Groq:   openai/gpt-oss-120b, openai/gpt-oss-20b, qwen/qwen3.8-27b
          (exact IDs from a live --list-models call, 2026-11-30).
  NVIDIA NIM: minimaxai/minimax-m3.1-flash, z-ai/glm-5.3-flash
          (exact IDs from a live --list-models call, 2026-12-01; the
          primary reasons before answering, so it is never called with
          max_tokens below 256 — a tiny budget returns empty content).
  OpenRouter: nvidia/nemotron-3.5-lightning:free, liquid/lfm-3-1.7b:free
          (exact IDs from a live --list-models call, 2026-12-01; the
          :free list rotates, so read it live instead of hard-coding
          new names. Both wired models reason before answering, so
          both are floored at 256 max_tokens like NIM's minimax.
          Free allowance is 50 requests/day SHARED across all its
          free models — the ledger enforces the provider total, not
          a per-model 50, so the lane cannot be burned by retries.
          The Gemma :free models 429'd upstream at probe time, which
          is why the two wired models are from different providers.)
  Cloudflare Workers AI: @cf/meta/llama-3.1-8b-fast-v2
          (the API routes @cf/meta/llama-3.1-8b-instruct to this
          fast-v2 variant; the fast-v2 id is directly callable,
          verified live 2026-12-01. NOT OpenAI-compatible: the API is
          POST .../accounts/{id}/ai/run/{model} with {"messages": [...]}
          and replies {"success": true, "result": {"response": "..."}}.
          Free tier is 10,000 Neurons/day per account (UTC reset);
          the API reports the neuron cost per call in
          result.usage.neurons — measured ~0.257 neurons for a
          40-token call, so the budget is effectively unreachable at
          pipeline volumes. The ledger records requests + total_tokens
          for visibility; rpd/tpd are generous guardrails only, NOT
          a per-model token cap.)
  Pollinations (keyless, LAST resort): openai-fast (GPT-6 Luna).
          Free Classic tier is 1 req/45s and 100 replies/day per egress
          IP (shared here, often already spent); it ignores temperature,
          so its output is never trusted without deterministic validation.

Per-task try-orders (capability-aware, 2026-12-01; demand measured in
hidden_files/model-pool-management-2026-12-01/phase1-measurement.md):
  'extract' is the live tick — ~150 verdicts/day (judgment) plus rare
  supplier-message extraction. Order: strong first (a wrong verdict
  re-holds a product), plentiful budgets before scarce ones (Cloudflare
  ~39k calls/day and Google 500/day before OpenRouter's shared 50/day),
  Pollinations last. 'match' is offline catalog judgment — reasoning
  helps and a batch fits in OpenRouter's 50/day, so the reasoning lanes
  come before Cloudflare there. 'embed' is Google-only.
  The 2.5-flash grounding reservation is preserved: gemini-2.5-flash is
  NOT in this pool (it grounds only, ~16 prompts/day); the grounded
  market-search path never goes through the router (gemini.py).
  The indexed Google key lanes (G-01, G-02, G-03, G-04, G-05, G-06, G-07) sit immediately after the
  workspace Google slots in both orders — the workspace lane is tried
  exactly as before, the new lanes are overflow only.
  Reserves generalise Google's reserve_rpd: OpenRouter keeps the last
  OPENROUTER_RESERVE_RPD requests of its shared 50/day for 'match'
  (judgment) only — 'extract' falls through once the lane is down to
  the reserve, instead of burning it on bulk verdicts.
  A GET /pipeline/model-status route (app.py) exposes router.status()
  plus the task orders, so exhaustion is visible before it blocks work.

Fallback rules (per model, in order):
  - 429 / quota exhaustion -> block that model (60 s, or the Retry-After /
    Pacific reset when the provider says so) and try the next model.
  - 404 -> model unavailable for this project: block 15 min, try next.
  - 503 / transport failure -> pause that model briefly, try next.
  - If every model is exhausted/unavailable, raise ModelUnavailable (the
    caller decides whether to defer; the router never sleeps, never buys).

Groq key: ONLY via the custom.groq connector's dynamic-credentials
surrogate (same pattern as groq_chat.py) — never in chat, files, env vars
or logs. Groq sits behind Cloudflare (error 1010 for the default urllib
User-Agent); the helper User-Agent is kept here. Redirects are refused.

NVIDIA NIM key: ONLY via the custom.nvidia_nim connector's
dynamic-credentials surrogate (same pattern as nvidia_nim_chat.py) —
never in chat, files, env vars or logs. Same OpenAI-compatible chat API
as Groq; the egress proxy passes integrate.api.nvidia.com through.
Redirects are refused.

OpenRouter key: ONLY via the custom.openrouter connector's
dynamic-credentials surrogate (same pattern as openrouter_chat.py) —
never in chat, files, env vars or logs. Same OpenAI-compatible chat API
as Groq/NIM; the egress proxy passes openrouter.ai through.
Redirects are refused.

Cloudflare Workers AI token: ONLY via the custom.cloudflare connector's
dynamic-credentials surrogate (same pattern as cloudflare_chat.py) —
never in chat, files, env vars or logs. The Account ID is part of the
request URL and is NOT a secret. The API is NOT OpenAI-compatible
(see _cloudflare_chat). Redirects are refused.

Google key (workspace): via the existing Railway staging-vars pattern
(the caller fetches it transiently and hands the built FreeGoogleRouter
in). Indexed Google keys (G-01, G-02, G-03, G-04, G-05, G-06, G-07): ONLY via their connector's
dynamic-credentials surrogate (custom.google-g1 / custom.google-g2 /
custom.google-g3 / custom.google-g4 / custom.google-g5 /
custom.google-g6 / custom.google-g7,
query_param placement, same pattern as the gemini_call.py helpers) —
never in chat, files, env vars or logs. A 401/403 marks the whole index
revoked (persistent) and the lane is skipped thereafter; un-revoking is
a manual DELETE from google_key_revocations.

Live in the host tick since the 2026-11-30 API sweep: catalog/gemini.py
_generation_post tries this pool first (env-gated by
MODEL_ROUTER_ENABLED=1, set by the launcher) and falls back to the
Google-only path when the pool is off, exhausted, or the reply is not
clean JSON. Neither the Groq nor the NVIDIA NIM key is an env var: both
arrive per-request via their connector surrogates. Deterministic rules
still decide; models extract and advise only. Verdicts only — never set
prices, never auto-apply matches.

Local build only: no host restart, no staging deploy, no WordPress changes.
"""
import hashlib
import json
import os
import sqlite3
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
from datetime import datetime, timedelta
from zoneinfo import ZoneInfo

sys.path.insert(0, "/opt/muse/skills/custom-connector-setup/bin")
from dynamic_credentials import (
    add_surrogate_to_request, read_json_response,
    url_with_surrogate_query_param,
)

try:
    # Capability registry (2026-12-01): what each model can actually
    # do. Guarded — if the registry file is absent (partial deploy),
    # the router still works; validation and the status readout are
    # simply skipped.
    from catalog import model_capabilities as _capabilities
except Exception:  # pragma: no cover - missing registry file
    _capabilities = None

GROQ_CHAT_URL = "https://api.groq.com/openai/v1/chat/completions"
# Normal client User-Agent: Groq/Cloudflare returns error 1010 for the
# default urllib User-Agent. Keep this header on every Groq request.
GROQ_USER_AGENT = "Mozilla/5.0 (X11; Linux x86_64) Muse/1.0"

# Free-tier budgets (vendor docs, Nov 2026; per model, Pacific-day reset).
# Groq: ~30 RPM / 1,000 RPD / 200k tokens/day per model.
GROQ_MODELS = [
    {"provider": "groq", "model": "openai/gpt-oss-120b",
     "tasks": ["extract", "match"], "rpm": 30, "tpm": 8000,
     "rpd": 1000, "tpd": 200000},
    {"provider": "groq", "model": "openai/gpt-oss-20b",
     "tasks": ["extract", "match"], "rpm": 30, "tpm": 8000,
     "rpd": 1000, "tpd": 200000},
    {"provider": "groq", "model": "qwen/qwen3.8-27b",
     "tasks": ["extract", "match"], "rpm": 30, "tpm": 8000,
     "rpd": 1000, "tpd": 200000},
]

NVIDIA_NIM_CHAT_URL = "https://integrate.api.nvidia.com/v1/chat/completions"
NVIDIA_NIM_USER_AGENT = "Mozilla/5.0 (X11; Linux x86_64) Muse/1.0"

# Free-tier budgets (vendor docs, Nov 2026; per account, Pacific-day reset).
# NVIDIA NIM: ~40 RPM / ~10,000 RPD per account, no card. No token/day cap
# is documented, so tpd is a generous guardrail and the request cap binds.
# minimax-m3.1-flash reasons before answering: never call it with
# max_tokens below 256 (enforced in _openai_chat), or short replies come
# back empty. glm-5.3-flash is the fallback (flash-class, same live list).
NVIDIA_NIM_MODELS = [
    {"provider": "nvidia", "model": "minimaxai/minimax-m3.1-flash",
     "tasks": ["extract", "match"], "rpm": 40, "tpm": 8000,
     "rpd": 10000, "tpd": 2000000},
    {"provider": "nvidia", "model": "z-ai/glm-5.3-flash",
     "tasks": ["extract", "match"], "rpm": 40, "tpm": 8000,
     "rpd": 10000, "tpd": 2000000},
]

OPENROUTER_CHAT_URL = "https://openrouter.ai/api/v1/chat/completions"
OPENROUTER_USER_AGENT = "Mozilla/5.0 (X11; Linux x86_64) Muse/1.0"

# Free-tier budgets (vendor docs, Dec 2026; per account, Pacific-day
# reset). OpenRouter free: 50 requests/day and 20 RPM, SHARED across all
# its free models — rpd=50 here is the provider cap, enforced as a
# shared total in _model_budget_left, not per model. No token/day cap is
# documented, so tpd is a generous guardrail and the request cap binds.
# IDs are from a live --list-models call, 2026-12-01; the :free list
# rotates, so read it live before wiring a new name. Both wired models
# reason before answering: never call either with max_tokens below 256
# (enforced in _openai_chat), or short replies come back empty.
# Primary is nemotron-3.5-lightning (verified live 2026-12-01: "ok" in
# 1.6s, $0). Fallback is liquid/lfm-3-1.7b (verified live 2026-12-01:
# "Ok!", $0) — a different provider, so a shared-pool 429 on one does
# not take out the other. The two Gemma :free models both 429'd upstream
# at probe time, so neither was wired.
OPENROUTER_MODELS = [
    {"provider": "openrouter", "model": "nvidia/nemotron-3.5-lightning:free",
     "tasks": ["extract", "match"], "rpm": 20, "tpm": 8000,
     "rpd": 50, "tpd": 2000000},
    {"provider": "openrouter", "model": "liquid/lfm-3-1.7b:free",
     "tasks": ["extract", "match"], "rpm": 20, "tpm": 8000,
     "rpd": 50, "tpd": 2000000},
]

# OpenRouter reserve (Phase 2, 2026-12-01): the shared 50 free
# requests/day is the scarcest extract/match lane (live demand is
# ~150 verdicts/day), and both wired models reason — the lane is most
# valuable for 'match' (catalog judgment), where reasoning helps and a
# batch fits in 50. Keep the last OPENROUTER_RESERVE_RPD requests of
# the shared day for the reserved tasks; 'extract' falls through to
# the next lane once the shared remaining budget reaches the reserve,
# instead of burning judgment budget on bulk verdicts. This generalises
# Google's reserve_rpd (google_quota.py) to the pool.
OPENROUTER_RESERVE_RPD = 10
OPENROUTER_RESERVE_TASKS = ("match",)

# Cloudflare Workers AI — NOT OpenAI-compatible. The API is
# POST https://api.cloudflare.com/client/v4/accounts/{id}/ai/run/{model}
# with {"messages": [...]} and replies
# {"success": true, "result": {"response": "...", "usage": {...}}}.
# The Account ID is part of the request URL and is NOT a secret.
# Free-tier budget (vendor docs, Dec 2026; per account, UTC-day reset):
# 10,000 Neurons/day, no card. The API reports the neuron cost per call
# in result.usage.neurons (measured 2026-12-01: ~0.257 neurons for a
# 40-token call), so at pipeline volumes the neuron budget is effectively
# unreachable. The ledger records requests + total_tokens for visibility;
# rpd/tpd below are generous guardrails only, NOT a per-model token cap.
# Model: the API routes @cf/meta/llama-3.1-8b-instruct to
# @cf/meta/llama-3.1-8b-fast-v2; the fast-v2 id is directly callable
# (verified live 2026-12-01: "Ok.", 40 tokens, 0.257 neurons), so wire
# the model the API actually serves. llama-3.1-8b does not reason, so
# no 256 max_tokens floor (unlike NIM's minimax / OpenRouter's models).
CLOUDFLARE_ACCOUNT_ID = "9d652af87f83495ba98013e386305d25"
CLOUDFLARE_CHAT_URL_TEMPLATE = \
    "https://api.cloudflare.com/client/v4/accounts/{}/ai/run/{}"
CLOUDFLARE_USER_AGENT = "Mozilla/5.0 (X11; Linux x86_64) Muse/1.0"
CLOUDFLARE_MODELS = [
    {"provider": "cloudflare", "model": "@cf/meta/llama-3.1-8b-fast-v2",
     "tasks": ["extract", "match"], "rpm": 30, "tpm": 8000,
     "rpd": 10000, "tpd": 2000000},
]

# Pollinations (keyless, OpenAI-compatible) — LAST resort only. The free
# Classic tier is 1 req/45s and 100 replies/day PER EGRESS IP, and this VM's
# egress IP is shared, so the cap is often already spent (402/503 at probe
# time 2026-11-30). GPT-6 Luna ignores temperature/seed (non-deterministic),
# so its output is never trusted without the deterministic JSON validation
# the callers apply. It costs nothing and needs no key, so it is the final
# fallback before the Google path — never the first choice.
POLLINATIONS_MODELS = [
    {"provider": "pollinations", "model": "openai-fast",
     "tasks": ["extract", "match"], "rpm": 1, "rpd": 100, "tpd": 150000},
]
POLLINATIONS_CHAT_URL = "https://text.pollinations.ai/openai/v1/chat/completions"
POLLINATIONS_USER_AGENT = "Mozilla/5.0 (X11; Linux x86_64) Muse/1.0"
POLLINATIONS_PACE_SECONDS = 45

# RPM pacing + prompt/response cache (2026-12-01, owner-approved next
# build after the restriction-avoidance investigation). Both are
# limit-respecting only: pacing enforces the per-minute caps the
# configs already declare, and the cache avoids re-running the model
# on an identical prompt. Neither circumvents any provider quota.
# RPM: declared rpm (3 for Google keys, 30 Groq, ...) was NOT enforced
# pre-call — only daily RPD/TPD were checked. The per-minute sliding
# window below is checked in _model_budget_left, so an RPM-exceeded
# model is skipped exactly like a daily-exhausted one and the caller
# falls through to the next lane/provider. The workspace Google slots
# are the exception: their RPM is enforced inside FreeGoogleRouter
# (google_quota.py reserve() counts the same 60 s window and defers),
# so this router does not double-enforce them.
# Cache: extract/match ONLY — never market/grounding (prices change;
# grounding is fresh by design). Keyed by (task, prompt, max_tokens),
# TTL-bounded, entry-bounded (same eviction pattern as
# google_quota.py's google_ai_cache, which the sync path already uses).
MODEL_CACHE_TTL_SECONDS = 3600
MODEL_CACHE_MAX_ENTRIES = 500
CACHEABLE_TASKS = ("extract", "match")

# gemini-2.5-flash is RESERVED for grounding (task 'market') only
# (owner decision 2026-12-01): it is the only free model that grounds,
# and a grounding 429 blocks its whole shared budget bucket until reset.
# It must never appear here for extract/match — the Google fallback for
# those tasks is 3.1-flash-lite + 3.5-flash-lite. Grounding never goes
# through this pool (gemini.py grounded_generate, task 'market').
# 3.1-flash-lite first: verified 2026-12-05 (200 in 1.9 s on the
# workspace key; Railway GOOGLE_FREE_MODELS lists it qualified, rpm 12
# / rpd 450 — 9x the 3.5 lane). gemma-4-26b REMOVED 2026-12-05: it 404s
# for this project's key (probed 2026-11-30, confirmed twice in the
# 2026-12-05 liveness test) and wasted a fallback step on every
# Google-lane exhaustion.
GOOGLE_MODELS = [
    {"provider": "google", "model": "gemini-3.1-flash-lite",
     "tasks": ["extract", "match"]},
    {"provider": "google", "model": "gemini-3.5-flash-lite",
     "tasks": ["extract", "match"]},
]

# Indexed Google API keys (owner key-indexing plan, 2026-12-01). Each
# additional Google account gets its own index (G-01, G-02, ...) and its
# own Secure Vault entry (connector custom.google-g<NN>), so a revocation
# traces to exactly one account. A lane is extract/match ONLY — never
# grounding, never gemini-2.5-flash: new accounts do not get 2.5-flash
# (404 "no longer available to new users", verified 2026-12-01 on G-01
# through G-07), and grounding is billing-gated on them (429 on
# 3.5-flash-lite and 4-hydrogen). Grounding stays on the workspace key's
# 2.5-flash only. The key reaches the host per-request via the connector
# surrogate (query_param placement, same pattern as the gemini_call.py
# helpers) — never on disk, env vars or git. Budgets are provisional
# guardrails: gemini-3.5-flash-lite mirrors the workspace lane's
# verified config for the same model (rpm 3, tpm 50000, rpd 50 — LIVE
# Railway config, 2026-12-01); gemini-3.8-flash uses the same values
# provisionally (no verified config exists for it — it 503'd on first
# probe). gemini-3.1-flash-lite has its VERIFIED budget in
# GOOGLE_KEY_MODEL_BUDGETS below (rpm 12, tpm 200000, rpd 450 — the
# workspace GOOGLE_FREE_MODELS config, 2026-12-05 liveness test);
# gemini-3.6-flash and gemini-4-hydrogen use the same-as-3.8 values
# provisionally (no verified budget — both answered fast in the
# 2026-12-05 liveness test: 3.6 in 1.6 s, 4-hydrogen in 3.8 s).
# tpd 200000 is a generous guardrail that never binds (rpd 50 binds
# first at pipeline volumes). The provider's 429 is the binding limit;
# raise the guardrails only after live 429s show the real per-account
# caps. Within a lane the try-order is 3.1, 3.5, 3.6, 4-hydrogen, 3.8:
# the fast lanes first, the slow 3.8-flash (17-55 s) last. To add a key:
# one GOOGLE_KEY_LANES entry (index + connector); the pool entries,
# orders and status follow. The pool id for a lane is
# "<index>/<model>" (e.g. "G-01/gemini-3.5-flash-lite"), so the ledger
# and the status readout count usage per key.
GOOGLE_KEY_LANES = [
    {"index": "G-01", "connector": "custom.google-g1",
     "models": ["gemini-3.1-flash-lite", "gemini-3.5-flash-lite", "gemini-3.6-flash", "gemini-4-hydrogen", "gemini-3.8-flash"],
     "tasks": ["extract", "match"], "rpm": 3, "tpm": 50000, "rpd": 50,
     "tpd": 200000},
    {"index": "G-02", "connector": "custom.google-g2",
     "models": ["gemini-3.1-flash-lite", "gemini-3.5-flash-lite", "gemini-3.6-flash", "gemini-4-hydrogen", "gemini-3.8-flash"],
     "tasks": ["extract", "match"], "rpm": 3, "tpm": 50000, "rpd": 50,
     "tpd": 200000},
    {"index": "G-03", "connector": "custom.google-g3",
     "models": ["gemini-3.1-flash-lite", "gemini-3.5-flash-lite", "gemini-3.6-flash", "gemini-4-hydrogen", "gemini-3.8-flash"],
     "tasks": ["extract", "match"], "rpm": 3, "tpm": 50000, "rpd": 50,
     "tpd": 200000},
    {"index": "G-04", "connector": "custom.google-g4",
     "models": ["gemini-3.1-flash-lite", "gemini-3.5-flash-lite", "gemini-3.6-flash", "gemini-4-hydrogen", "gemini-3.8-flash"],
     "tasks": ["extract", "match"], "rpm": 3, "tpm": 50000, "rpd": 50,
     "tpd": 200000},
    {"index": "G-05", "connector": "custom.google-g5",
     "models": ["gemini-3.1-flash-lite", "gemini-3.5-flash-lite", "gemini-3.6-flash", "gemini-4-hydrogen", "gemini-3.8-flash"],
     "tasks": ["extract", "match"], "rpm": 3, "tpm": 50000, "rpd": 50,
     "tpd": 200000},
    {"index": "G-06", "connector": "custom.google-g6",
     "models": ["gemini-3.1-flash-lite", "gemini-3.5-flash-lite", "gemini-3.6-flash", "gemini-4-hydrogen", "gemini-3.8-flash"],
     "tasks": ["extract", "match"], "rpm": 3, "tpm": 50000, "rpd": 50,
     "tpd": 200000},
    {"index": "G-07", "connector": "custom.google-g7",
     "models": ["gemini-3.1-flash-lite", "gemini-3.5-flash-lite", "gemini-3.6-flash", "gemini-4-hydrogen", "gemini-3.8-flash"],
     "tasks": ["extract", "match"], "rpm": 3, "tpm": 50000, "rpd": 50,
     "tpd": 200000},
]
GOOGLE_KEY_USER_AGENT = "Mozilla/5.0 Muse/1.0"

# Per-model budget overrides for the key lanes (verified 2026-12-05
# liveness test): 3.1-flash-lite's workspace config is verified (rpm 12,
# tpm 200000, rpd 450); 3.6-flash and 4-hydrogen have no verified budget
# and use the lane's provisional same-as-3.8 guardrails pending live 429s.
GOOGLE_KEY_MODEL_BUDGETS = {
    "gemini-3.1-flash-lite": {"rpm": 12, "tpm": 200000, "rpd": 450,
                              "tpd": 200000},
}

# Reasoning key-lane models (verified 2026-12-05): gemini-3.6-flash and
# gemini-4-hydrogen spend ~60 thinking tokens before answering
# (thoughtsTokenCount in usageMetadata), so a small maxOutputTokens
# budget is consumed by thinking and the reply comes back MAX_TOKENS
# (4-hydrogen returned EMPTY text at max_tokens=64). The transport
# floors them at 256, like NIM's minimax / OpenRouter's reasoning
# models; the cap is a ceiling, not a target, so it costs nothing when
# the reply is short. 3.5-flash-lite and 3.8-flash show no thinking
# tokens and are not floored.
GOOGLE_KEY_REASONING_MODELS = frozenset({"gemini-3.6-flash",
                                         "gemini-4-hydrogen"})
GOOGLE_KEY_REASONING_MIN_TOKENS = 256


def _google_key_pool_entries():
    entries = []
    for lane in GOOGLE_KEY_LANES:
        for model in lane["models"]:
            budget = GOOGLE_KEY_MODEL_BUDGETS.get(model, lane)
            entries.append({
                "provider": "google-key",
                "model": f"{lane['index']}/{model}",
                "index": lane["index"],
                "connector": lane["connector"],
                "key_model": model,
                "tasks": list(lane["tasks"]),
                "rpm": budget["rpm"], "tpm": budget["tpm"],
                "rpd": budget["rpd"], "tpd": budget["tpd"],
            })
    return entries


GOOGLE_KEY_MODELS = _google_key_pool_entries()

EMBED_MODEL = "gemini-embedding-001"

# Per-task try-orders (capability-aware, Phase 2, 2026-12-01).
# 'extract' (live tick: verdicts + rare supplier extraction): strong
# first for verdict reliability, then plentiful budgets before scarce
# ones — Groq (3,000 RPD) and NIM (10,000 RPD) first, Cloudflare
# (~39k calls/day) next, Google (500/day) next, OpenRouter (shared
# 50/day) only when the plentiful lanes are exhausted, Pollinations
# last. 'match' (offline catalog judgment): reasoning lanes first —
# Groq-120b, NIM-minimax, OpenRouter-nemotron — because judgment
# quality matters more than cheapness and a batch fits in OpenRouter's
# 50/day; Cloudflare after the reasoning lanes. 'embed' is
# Google-only (EMBED_MODEL). DEFAULT_ORDER is the extract order, kept
# for backward compatibility (callers that pass no task, and the
# constructor's default).
_EXTRACT_ORDER = [m["model"] for m in GROQ_MODELS] + \
    [m["model"] for m in NVIDIA_NIM_MODELS] + \
    [m["model"] for m in CLOUDFLARE_MODELS] + \
    [m["model"] for m in GOOGLE_MODELS] + \
    [m["model"] for m in GOOGLE_KEY_MODELS] + \
    [m["model"] for m in OPENROUTER_MODELS] + \
    [m["model"] for m in POLLINATIONS_MODELS]

_MATCH_ORDER = [
    GROQ_MODELS[0]["model"],       # gpt-oss-120b (strongest)
    NVIDIA_NIM_MODELS[0]["model"],  # minimax-m3.1-flash (reasons)
    OPENROUTER_MODELS[0]["model"],  # nemotron-3.5-lightning:free (reasons)
    GROQ_MODELS[1]["model"],       # gpt-oss-20b
    GROQ_MODELS[2]["model"],       # qwen/qwen3.8-27b
    NVIDIA_NIM_MODELS[1]["model"],  # glm-5.3-flash (reasons)
    OPENROUTER_MODELS[1]["model"],  # liquid/lfm-3-1.7b:free (reasons)
    CLOUDFLARE_MODELS[0]["model"],  # llama-3.1-8b-fast-v2
    ] + [m["model"] for m in GOOGLE_MODELS] + \
    [m["model"] for m in GOOGLE_KEY_MODELS] + \
    [m["model"] for m in POLLINATIONS_MODELS]

TASK_ORDERS = {"extract": _EXTRACT_ORDER, "match": _MATCH_ORDER}

DEFAULT_ORDER = list(_EXTRACT_ORDER)


class ModelUnavailable(RuntimeError):
    """Every model in the pool is exhausted or unavailable for this task."""


class _NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        raise RuntimeError("redirect refused, verify the endpoint")


def extract_json_block(raw):
    """Return the first {...} JSON block in model output (Groq has no
    responseSchema, so replies may carry prose around the JSON)."""
    try:
        return json.loads(raw)
    except ValueError:
        pass
    start, end = raw.find("{"), raw.rfind("}")
    if start < 0 or end <= start:
        raise ValueError("no JSON object in model output")
    return json.loads(raw[start:end + 1])


def _pacific_day(now=None):
    local = datetime.fromtimestamp(now or time.time(),
                                   ZoneInfo("America/Los_Angeles"))
    return local.date().isoformat()


class MultiProviderRouter:
    """One interface over Google + Groq + NVIDIA NIM + OpenRouter +
    Cloudflare Workers AI, with per-model budgets and automatic
    fallback. ``google_router`` is a configured FreeGoogleRouter (or
    None, in which case only the non-Google providers are available)."""

    def __init__(self, google_router=None, db_path=None,
                 order=None, clock=time.time):
        self.google_router = google_router
        self.db_path = db_path or os.environ.get(
            "MODEL_ROUTER_DB_PATH", "/tmp/model-router-quota.sqlite")
        # An explicit order (pins/tests) wins for every task; otherwise
        # each task uses its own preference list (order_for).
        self._explicit_order = order is not None
        self.order = list(order) if order else list(DEFAULT_ORDER)
        self.task_orders = {task: list(models)
                            for task, models in TASK_ORDERS.items()}
        self.clock = clock
        self.history = []  # (task, model, ok) — which model did each call
        self._pool = {m["model"]: m for m in
                      GROQ_MODELS + NVIDIA_NIM_MODELS + OPENROUTER_MODELS +
                      CLOUDFLARE_MODELS +
                      GOOGLE_MODELS + GOOGLE_KEY_MODELS + POLLINATIONS_MODELS}
        # Capability registry (2026-12-01): the pool + task orders must
        # match what the models can actually do (grounding is workspace
        # 2.5-flash only; the indexed keys never ground). Violations are
        # logged, never raised — a registry drift must not break the
        # live tick. Tests assert zero violations.
        self.capability_violations = []
        if _capabilities is not None:
            try:
                self.capability_violations = _capabilities.validate_pool(
                    self._pool, self.task_orders)
            except Exception:
                self.capability_violations = ["capability validation failed"]
            for violation in self.capability_violations:
                print(f"  [router] capability violation: {violation}")
        self._init_db()

    def _init_db(self):
        db = sqlite3.connect(self.db_path)
        try:
            # Per-model usage ledger for every OpenAI-compatible provider
            # (Groq, NVIDIA NIM, OpenRouter, Pollinations). The table name
            # is historical; it is not Groq-only. The Google budget lives
            # in the FreeGoogleRouter.
            db.execute("CREATE TABLE IF NOT EXISTS groq_usage ("
                       "day TEXT NOT NULL, model TEXT NOT NULL, "
                       "requests INTEGER NOT NULL DEFAULT 0, "
                       "tokens INTEGER NOT NULL DEFAULT 0, "
                       "PRIMARY KEY(day, model))")
            db.execute("CREATE TABLE IF NOT EXISTS model_blocks ("
                       "model TEXT PRIMARY KEY, until REAL NOT NULL)")
            # Indexed Google keys (G-01, G-02, ...): a 401/403 marks the
            # whole index revoked, persistently — the lane is then skipped
            # for every task until the revocation is cleared by hand
            # (a manual DELETE from this table; document it in the build
            # log). One row per index, never per model: a bad key is bad
            # for all its models.
            db.execute("CREATE TABLE IF NOT EXISTS google_key_revocations ("
                       "key_index TEXT PRIMARY KEY, revoked_at REAL NOT NULL, "
                       "status_code INTEGER NOT NULL)")
            # RPM pacing (2026-12-01): one row per served call, so the
            # per-minute sliding window can be counted pre-call. Only
            # the last 60 s matters; rows older than an hour are pruned
            # on each record to bound the table.
            db.execute("CREATE TABLE IF NOT EXISTS model_minute_calls ("
                       "model TEXT NOT NULL, started REAL NOT NULL)")
            db.execute("CREATE INDEX IF NOT EXISTS model_minute_calls_idx "
                       "ON model_minute_calls(model, started)")
            # Prompt/response cache (2026-12-01): extract/match only,
            # keyed by (task, prompt hash); TTL + entry bound enforced
            # in _cache_get/_cache_put. Never market/grounding.
            db.execute("CREATE TABLE IF NOT EXISTS model_response_cache ("
                       "task TEXT NOT NULL, prompt_hash TEXT NOT NULL, "
                       "response TEXT NOT NULL, model TEXT NOT NULL, "
                       "created REAL NOT NULL, "
                       "PRIMARY KEY(task, prompt_hash))")
        finally:
            db.close()
        os.chmod(self.db_path, 0o600)

    # -- OpenAI-compatible provider budget ledger ---------------------------
    def _model_blocked_until(self, model):
        db = sqlite3.connect(self.db_path)
        try:
            row = db.execute("SELECT until FROM model_blocks WHERE model=?",
                             (model,)).fetchone()
            return row[0] if row else 0.0
        finally:
            db.close()

    def _model_block(self, model, seconds):
        db = sqlite3.connect(self.db_path)
        try:
            db.execute("INSERT INTO model_blocks VALUES (?,?) "
                       "ON CONFLICT(model) DO UPDATE SET until=MAX(until, excluded.until)",
                       (model, self.clock() + seconds))
            db.commit()
        finally:
            db.close()

    def _revoke_key_index(self, index, status_code):
        """Mark a Google key index revoked, persistently.

        A 401/403 means the key is invalid at the provider, so the lane
        is skipped for every task until the revocation is cleared by
        hand (a manual DELETE from google_key_revocations). Never
        raises: a logging failure must not break the fallback.
        """
        try:
            db = sqlite3.connect(self.db_path)
            try:
                db.execute("INSERT INTO google_key_revocations "
                           "VALUES (?,?,?) "
                           "ON CONFLICT(key_index) DO UPDATE SET "
                           "revoked_at=excluded.revoked_at, "
                           "status_code=excluded.status_code",
                           (index, self.clock(), int(status_code)))
                db.commit()
            finally:
                db.close()
        except Exception:
            pass

    def _key_index_revoked(self, index):
        db = sqlite3.connect(self.db_path)
        try:
            row = db.execute("SELECT revoked_at FROM google_key_revocations "
                             "WHERE key_index=?", (index,)).fetchone()
            return row is not None
        finally:
            db.close()

    def key_index_status(self):
        """Per-index readout for the status route: models, revocation
        state, and today's usage from the ledger (per indexed model id).

        Each entry carries the index aggregates the management readout
        needs — calls today, quota used and quota remaining against the
        per-key guardrails — so /pipeline/model-status (which serialises
        status() directly) shows usage vs cap PER KEY, not just per
        provider. The first entry is "current", the workspace key: its
        usage lives in the FreeGoogleRouter's own ledger, not groq_usage,
        so it is aggregated from google_router.status() (the pool's
        workspace models only); without a google_router its limits are
        unknown (None) rather than zero. The FreeGoogleRouter ledger
        tracks requests per day but not tokens per day, so "current"
        has no tokens_today.
        """
        out = [self._workspace_key_status()]
        for lane in GOOGLE_KEY_LANES:
            index = lane["index"]
            db = sqlite3.connect(self.db_path)
            try:
                row = db.execute("SELECT revoked_at, status_code FROM "
                                 "google_key_revocations WHERE key_index=?",
                                 (index,)).fetchone()
                models = []
                for model in lane["models"]:
                    full_id = f"{index}/{model}"
                    used = db.execute("SELECT requests, tokens FROM groq_usage "
                                      "WHERE day=? AND model=?",
                                      (_pacific_day(), full_id)).fetchone()
                    used_req, used_tok = used or (0, 0)
                    models.append({"model": full_id,
                                   "rpd_limit": self._pool[full_id]["rpd"],
                                   "rpd_used": used_req,
                                   "tokens_used": used_tok})
            finally:
                db.close()
            calls = sum(m["rpd_used"] for m in models)
            tokens = sum(m["tokens_used"] for m in models)
            limit = sum(m["rpd_limit"] for m in models)
            out.append({"key_index": index, "connector": lane["connector"],
                        "models": models,
                        "calls_today": calls,
                        "tokens_today": tokens,
                        "rpd_used": calls,
                        "rpd_limit": limit,
                        "rpd_remaining": max(0, limit - calls),
                        "revoked": row is not None,
                        "revoked_at": row[0] if row else None,
                        "revoked_status_code": row[1] if row else None})
        return out

    def _workspace_key_status(self):
        """The "current" (workspace key) entry for key_index_status().

        Aggregates the FreeGoogleRouter's per-model status for the
        pool's workspace Google slots (3.1-flash-lite, 3.5-flash-lite).
        Never raises: a ledger failure must not break the status route.
        """
        models = []
        if self.google_router is not None:
            try:
                wanted = {m["model"] for m in GOOGLE_MODELS}
                models = [dict(row) for row in self.google_router.status()
                          if row.get("model") in wanted]
            except Exception:
                models = []
        calls = sum(row.get("rpd_used", 0) for row in models)
        if self.google_router is None:
            limit = remaining = None
        else:
            limit = sum(row.get("rpd_limit", 0) for row in models)
            remaining = sum(row.get("rpd_remaining", 0) for row in models)
        return {"key_index": "current", "connector": "workspace",
                "models": models,
                "calls_today": calls,
                "tokens_today": None,
                "rpd_used": calls,
                "rpd_limit": limit,
                "rpd_remaining": remaining,
                "revoked": False,
                "revoked_at": None,
                "revoked_status_code": None}

    def _model_budget_left(self, model, task=None):
        """True if the model has daily budget left and is not blocked.

        For OpenRouter the shared 50/day lane keeps a reserve for the
        tasks that need its reasoning (``match``): other tasks may only
        spend it while the shared remaining budget is above
        OPENROUTER_RESERVE_RPD, so bulk verdicts cannot burn the
        judgment reserve. The reserved tasks may spend the lane to zero.
        The declared per-minute cap (``rpm``) is enforced here too as
        a sliding 60 s window: a model that already served ``rpm``
        calls in the last minute is skipped exactly like a
        daily-exhausted one, and generate_text falls through to the
        next lane/provider. Models with no ``rpm`` in their config
        (the workspace Google slots, whose RPM the FreeGoogleRouter
        enforces itself) skip this check.
        """
        if self._model_blocked_until(model) > self.clock():
            return False
        cfg = self._pool[model]
        # A revoked key index skips every model of that index, for every
        # task, until the revocation is cleared by hand.
        if cfg["provider"] == "google-key" and self._key_index_revoked(cfg["index"]):
            return False
        rpm = cfg.get("rpm")
        if rpm is not None and self._rpm_used(model) >= rpm:
            return False
        db = sqlite3.connect(self.db_path)
        try:
            if cfg["provider"] == "openrouter":
                # OpenRouter's 50 free requests/day is SHARED across all
                # its free models, not per model: count the provider
                # total, so the second model cannot burn a lane the
                # first one already spent. Tokens are still per model
                # (no token/day cap is documented; tpd is a guardrail).
                names = [m["model"] for m in OPENROUTER_MODELS]
                row = db.execute(
                    "SELECT COALESCE(SUM(requests),0) FROM groq_usage "
                    "WHERE day=? AND model IN (%s)" % ",".join(
                        "?" * len(names)),
                    (_pacific_day(), *names)).fetchone()
                used_req = row[0] if row else 0
                row = db.execute("SELECT tokens FROM groq_usage "
                                 "WHERE day=? AND model=?",
                                 (_pacific_day(), model)).fetchone()
                used_tok = row[0] if row else 0
                cap = cfg["rpd"]
                if task is not None and task not in OPENROUTER_RESERVE_TASKS:
                    cap -= OPENROUTER_RESERVE_RPD
                return used_req < cap and used_tok < cfg["tpd"]
            row = db.execute("SELECT requests, tokens FROM groq_usage "
                             "WHERE day=? AND model=?",
                             (_pacific_day(), model)).fetchone()
            used_req, used_tok = row or (0, 0)
        finally:
            db.close()
        return used_req < cfg["rpd"] and used_tok < cfg["tpd"]

    def _model_record(self, model, tokens):
        db = sqlite3.connect(self.db_path)
        try:
            db.execute("INSERT INTO groq_usage VALUES (?,?,1,?) "
                       "ON CONFLICT(day, model) DO UPDATE SET "
                       "requests=requests+1, tokens=tokens+excluded.tokens",
                       (_pacific_day(), model, max(0, int(tokens or 0))))
            db.commit()
        finally:
            db.close()

    # -- RPM pacing: per-minute sliding window ------------------------------
    def _record_minute_call(self, model):
        """Record one served call for the RPM window.

        Called by the real transports after a successful call, next to
        _model_record. Deliberately NOT inside _model_record: that
        method also seeds daily usage in tests, and a daily seed must
        not count as a call served in the last minute.
        """
        now = self.clock()
        db = sqlite3.connect(self.db_path)
        try:
            db.execute("INSERT INTO model_minute_calls VALUES (?,?)",
                       (model, now))
            db.execute("DELETE FROM model_minute_calls WHERE started<?",
                       (now - 3600,))
            db.commit()
        finally:
            db.close()

    def _rpm_used(self, model):
        """Calls served by ``model`` in the last 60 seconds (sliding)."""
        db = sqlite3.connect(self.db_path)
        try:
            row = db.execute(
                "SELECT COUNT(*) FROM model_minute_calls "
                "WHERE model=? AND started>?",
                (model, self.clock() - 60.0)).fetchone()
            return row[0] if row else 0
        finally:
            db.close()

    # -- Prompt/response cache: extract/match only --------------------------
    def _cache_key(self, task, prompt, max_tokens):
        """Hash of everything the reply depends on: task, prompt and
        max_tokens (a different token budget can truncate the reply
        differently, so it is part of the key)."""
        return hashlib.sha256(json.dumps(
            [task, prompt, max_tokens],
            ensure_ascii=False).encode("utf-8")).hexdigest()

    def _cache_get(self, task, prompt, max_tokens):
        """Return (text, serving model) for an identical cached call,
        or None on a miss or an expired entry (expired rows are
        dropped on lookup). Never serves market/grounding: those tasks
        are not in CACHEABLE_TASKS and always miss."""
        if task not in CACHEABLE_TASKS:
            return None
        key = self._cache_key(task, prompt, max_tokens)
        db = sqlite3.connect(self.db_path)
        try:
            row = db.execute(
                "SELECT response, model, created FROM model_response_cache "
                "WHERE task=? AND prompt_hash=?",
                (task, key)).fetchone()
            if row is None:
                return None
            if row[2] <= self.clock() - MODEL_CACHE_TTL_SECONDS:
                db.execute("DELETE FROM model_response_cache "
                           "WHERE task=? AND prompt_hash=?", (task, key))
                db.commit()
                return None
            return row[0], row[1]
        finally:
            db.close()

    def _cache_put(self, task, prompt, max_tokens, text, model):
        """Store a served reply. Extract/match only; bounded to
        MODEL_CACHE_MAX_ENTRIES rows (oldest evicted first, same
        pattern as google_quota.py's google_ai_cache). Never raises:
        a cache failure must not break the call that just succeeded.
        """
        if task not in CACHEABLE_TASKS:
            return
        try:
            key = self._cache_key(task, prompt, max_tokens)
            db = sqlite3.connect(self.db_path)
            try:
                db.execute("INSERT INTO model_response_cache "
                           "VALUES (?,?,?,?,?) "
                           "ON CONFLICT(task, prompt_hash) DO UPDATE SET "
                           "response=excluded.response, "
                           "model=excluded.model, created=excluded.created",
                           (task, key, text, model, self.clock()))
                db.execute("DELETE FROM model_response_cache WHERE rowid "
                           "NOT IN (SELECT rowid FROM model_response_cache "
                           "ORDER BY rowid DESC LIMIT ?)",
                           (MODEL_CACHE_MAX_ENTRIES,))
                db.commit()
            finally:
                db.close()
        except Exception:
            pass

    # -- OpenAI-compatible transport (Groq + Pollinations) -------------------
    def _openai_chat(self, model, prompt, max_tokens):
        """One chat completion on an OpenAI-compatible provider.

        Groq: keyed via the custom.groq connector surrogate (never in env /
        files / logs), normal client User-Agent (Cloudflare 1010 otherwise),
        redirects refused, output capped at 8192 (qwen rejects more).
        NVIDIA NIM: keyed via the custom.nvidia_nim connector surrogate
        (never in env / files / logs), same OpenAI-compatible chat API,
        output capped at 8192 and floored at 256 (minimax reasons first;
        a tiny budget returns empty content).
        OpenRouter: keyed via the custom.openrouter connector surrogate
        (never in env / files / logs), same OpenAI-compatible chat API,
        output capped at 8192 and floored at 256 (both wired models
        reason first; a tiny budget returns empty content).
        Pollinations: keyless, reply capped at 1500 tokens, 1 req/45s
        enforced by blocking the model for 45s after a successful call.
        A 402 (Pollinations free-limit exhausted) blocks until the next UTC
        midnight, when the per-IP daily cap resets.
        """
        cfg = self._pool[model]
        provider = cfg["provider"]
        if provider == "pollinations":
            url = POLLINATIONS_CHAT_URL
            user_agent = POLLINATIONS_USER_AGENT
            max_tokens = min(max_tokens, 1500)
        elif provider == "nvidia":
            url = NVIDIA_NIM_CHAT_URL
            user_agent = NVIDIA_NIM_USER_AGENT
            # minimax-m3.1-flash reasons before answering: a tiny budget is
            # spent on reasoning tokens and returns empty content. Floor 256.
            # 8192 cap is ample for an extraction or a judgment JSON object.
            max_tokens = max(min(max_tokens, 8192), 256)
        elif provider == "openrouter":
            url = OPENROUTER_CHAT_URL
            user_agent = OPENROUTER_USER_AGENT
            # Both wired models reason before answering (nemotron-3.5-lightning
            # and liquid/lfm-3-1.7b both spend most of a small budget on
            # reasoning tokens and return empty content). Floor 256, same
            # as NIM's minimax. 8192 cap is ample for an extraction or a
            # judgment JSON object.
            max_tokens = max(min(max_tokens, 8192), 256)
        else:  # groq
            url = GROQ_CHAT_URL
            user_agent = GROQ_USER_AGENT
            # Cap Groq output tokens: some Groq models (e.g. qwen3.8-27b)
            # reject max_tokens above their max completion length with HTTP 400.
            # 8192 is ample for an extraction or a judgment JSON object.
            max_tokens = min(max_tokens, 8192)
        body = json.dumps({
            "model": model,
            "messages": [
                {"role": "system",
                 "content": "Reply with JSON only, no other text."},
                {"role": "user", "content": prompt},
            ],
            "temperature": 0.0,
            "max_tokens": max_tokens,
        }).encode("utf-8")
        request = urllib.request.Request(
            url, data=body,
            headers={"User-Agent": user_agent,
                     "Content-Type": "application/json"},
            method="POST")
        if provider == "groq":
            add_surrogate_to_request(request, "custom.groq",
                                     allowed_hosts=["api.groq.com"])
        elif provider == "nvidia":
            add_surrogate_to_request(request, "custom.nvidia_nim",
                                     allowed_hosts=["integrate.api.nvidia.com"])
        elif provider == "openrouter":
            add_surrogate_to_request(request, "custom.openrouter",
                                     allowed_hosts=["openrouter.ai"])
        try:
            with urllib.request.build_opener(_NoRedirect()).open(
                    request, timeout=90) as response:
                data = read_json_response(response)
        except urllib.error.HTTPError as exc:
            if exc.code == 429:
                retry = 60
                try:
                    retry = int(exc.headers.get("Retry-After", "60"))
                except ValueError:
                    pass
                self._model_block(model, min(max(retry, 60), 3600))
                raise ModelUnavailable(f"{provider} {model} rate-limited (429)")
            if exc.code == 402:
                # Pollinations free-limit exhausted: the per-IP daily cap
                # resets at 00:00 UTC. Block until then (max 24h).
                now_utc = datetime.now(ZoneInfo("UTC"))
                midnight = (now_utc + timedelta(days=1)).replace(
                    hour=0, minute=0, second=0, microsecond=0)
                self._model_block(model, min(
                    (midnight - now_utc).total_seconds(), 86400))
                raise ModelUnavailable(f"{provider} {model} free limit (402)")
            if exc.code == 404:
                # Model not available to this account: block 15 min, fall back.
                self._model_block(model, 900)
                raise ModelUnavailable(f"{provider} {model} unavailable (404)")
            if exc.code in (500, 502, 503):
                self._model_block(model, 60)
                raise ModelUnavailable(f"{provider} {model} failed (HTTP {exc.code})")
            raise ModelUnavailable(f"{provider} {model} failed (HTTP {exc.code})")
        except Exception as exc:
            self._model_block(model, 30)
            raise ModelUnavailable(f"{provider} {model} transport failed: {exc}")
        usage = data.get("usage") or {}
        self._model_record(model, usage.get("total_tokens", 0))
        self._record_minute_call(model)
        if provider == "pollinations":
            # 1 req/45s on the free Classic tier: pace by blocking briefly.
            self._model_block(model, POLLINATIONS_PACE_SECONDS)
        choices = data.get("choices") or []
        if not choices or not (choices[0].get("message") or {}).get("content"):
            raise ModelUnavailable(f"{provider} {model} returned no content")
        return choices[0]["message"]["content"]

    # -- Cloudflare Workers AI transport (NOT OpenAI-compatible) -----------
    def _cloudflare_chat(self, model, prompt, max_tokens):
        """One chat completion on Cloudflare Workers AI.

        POST https://api.cloudflare.com/client/v4/accounts/{id}/ai/run/{model}
        with {"messages": [...]}; the reply is
        {"success": true, "result": {"response": "...", "usage": {...}}}.
        Token ONLY via the custom.cloudflare connector surrogate (never in
        env / files / logs); the Account ID is part of the URL and is NOT
        a secret. Redirects refused. max_tokens capped at 8192;
        llama-3.1-8b does not reason, so no 256 floor. The response also
        carries result.choices (OpenAI-shaped) as a fallback, and
        result.usage.neurons (the per-call cost against the 10,000
        Neurons/day free tier) — recorded in the log, not the ledger.
        Error mapping mirrors _openai_chat: 429/503/transport failure ->
        block briefly + next model; 404 -> block 15 min, never hard-fail;
        success:false or non-JSON -> ModelUnavailable.
        """
        url = CLOUDFLARE_CHAT_URL_TEMPLATE.format(
            CLOUDFLARE_ACCOUNT_ID, model)
        body = json.dumps({
            "messages": [
                {"role": "system",
                 "content": "Reply with JSON only, no other text."},
                {"role": "user", "content": prompt},
            ],
            "temperature": 0.0,
            "max_tokens": min(max_tokens, 8192),
        }).encode("utf-8")
        request = urllib.request.Request(
            url, data=body,
            headers={"User-Agent": CLOUDFLARE_USER_AGENT,
                     "Content-Type": "application/json"},
            method="POST")
        add_surrogate_to_request(request, "custom.cloudflare",
                                 allowed_hosts=["api.cloudflare.com"])
        try:
            with urllib.request.build_opener(_NoRedirect()).open(
                    request, timeout=90) as response:
                data = read_json_response(response)
        except urllib.error.HTTPError as exc:
            if exc.code == 429:
                retry = 60
                try:
                    retry = int(exc.headers.get("Retry-After", "60"))
                except ValueError:
                    pass
                self._model_block(model, min(max(retry, 60), 3600))
                raise ModelUnavailable(f"cloudflare {model} rate-limited (429)")
            if exc.code in (400, 404):
                # Model not available to this account (Workers AI answers
                # an unknown model id with 400, not 404): block 15 min,
                # fall back, never hard-fail.
                self._model_block(model, 900)
                raise ModelUnavailable(f"cloudflare {model} unavailable (HTTP {exc.code})")
            if exc.code in (500, 502, 503):
                self._model_block(model, 60)
                raise ModelUnavailable(f"cloudflare {model} failed (HTTP {exc.code})")
            raise ModelUnavailable(f"cloudflare {model} failed (HTTP {exc.code})")
        except Exception as exc:
            self._model_block(model, 30)
            raise ModelUnavailable(f"cloudflare {model} transport failed: {exc}")
        if not isinstance(data, dict) or not data.get("success"):
            raise ModelUnavailable(
                f"cloudflare {model} returned success:false: "
                f"{(data or {}).get('errors') if isinstance(data, dict) else data!r}")
        result = data.get("result") or {}
        usage = result.get("usage") or {}
        self._model_record(model, usage.get("total_tokens", 0))
        self._record_minute_call(model)
        text = result.get("response")
        if not text:
            # Fallback: the result also carries OpenAI-shaped choices.
            choices = result.get("choices") or []
            if choices:
                text = (choices[0].get("message") or {}).get("content")
        if isinstance(text, (dict, list)):
            # Workers AI JSON-decodes the reply when it is valid JSON:
            # result.response can arrive as a parsed object, not a
            # string (caught live 2026-12-01: a JSON extraction reply
            # came back as a dict). The tick expects text, so
            # re-serialize it instead of handing the caller a dict.
            text = json.dumps(text, ensure_ascii=False)
        if not text:
            raise ModelUnavailable(f"cloudflare {model} returned no content")
        return text

    def _google_key_generate(self, cfg, task, prompt, max_tokens):
        """One generateContent call on an indexed Google key (G-01…G-07).

        The key reaches the host per-request via the connector surrogate
        (query_param placement, same pattern as the gemini_call.py
        helpers) — never on disk, env vars or git. Only extract/match:
        a 'market' task or gemini-2.5-flash is refused outright (new
        accounts do not get 2.5-flash, and grounding is billing-gated
        on them). Returns (text, indexed model id) — the id carries the
        key index, so the caller logs which key served the call. A
        401/403 marks the whole index revoked (persistent, fail-closed)
        and raises ModelUnavailable; 429/404/503 block the model briefly
        and fall through like the other lanes.
        """
        index = cfg["index"]
        model = cfg["key_model"]
        model_id = cfg["model"]
        if task == "market" or model == "gemini-2.5-flash":
            raise ModelUnavailable(
                f"google-key {index} never serves grounding or "
                f"gemini-2.5-flash")
        # Reasoning models (3.6-flash, 4-hydrogen) spend ~60 thinking
        # tokens before answering: floor their max_tokens at 256 (see
        # GOOGLE_KEY_REASONING_MODELS), or the reply comes back
        # MAX_TOKENS — or empty — on a small budget.
        if model in GOOGLE_KEY_REASONING_MODELS:
            max_tokens = max(max_tokens, GOOGLE_KEY_REASONING_MIN_TOKENS)
        url = url_with_surrogate_query_param(
            "https://generativelanguage.googleapis.com/v1beta/models/"
            f"{urllib.parse.quote(model, safe='-._')}:generateContent",
            cfg["connector"],
            allowed_hosts=["generativelanguage.googleapis.com"])
        body = json.dumps({
            "contents": [{"parts": [{"text": prompt}]}],
            "generationConfig": {"temperature": 0, "candidateCount": 1,
                                 "maxOutputTokens": max_tokens},
        }).encode("utf-8")
        request = urllib.request.Request(
            url, data=body,
            headers={"User-Agent": GOOGLE_KEY_USER_AGENT,
                     "Content-Type": "application/json"},
            method="POST")
        try:
            with urllib.request.build_opener(_NoRedirect()).open(
                    request, timeout=90) as response:
                data = read_json_response(response)
        except urllib.error.HTTPError as exc:
            if exc.code in (401, 403):
                self._revoke_key_index(index, exc.code)
                raise ModelUnavailable(
                    f"google-key {index} revoked (HTTP {exc.code})")
            if exc.code == 429:
                self._model_block(model_id, 60)
                raise ModelUnavailable(
                    f"google-key {index} {model} rate-limited (429)")
            if exc.code == 404:
                self._model_block(model_id, 900)
                raise ModelUnavailable(
                    f"google-key {index} {model} unavailable (404)")
            if exc.code in (500, 502, 503):
                self._model_block(model_id, 60)
                raise ModelUnavailable(
                    f"google-key {index} {model} failed (HTTP {exc.code})")
            raise ModelUnavailable(
                f"google-key {index} {model} failed (HTTP {exc.code})")
        except Exception as exc:
            self._model_block(model_id, 30)
            raise ModelUnavailable(
                f"google-key {index} {model} transport failed: {exc}")
        candidates = data.get("candidates") or []
        if len(candidates) != 1 or candidates[0].get("finishReason") != "STOP":
            raise ModelUnavailable(
                f"google-key {index} {model} incomplete generation")
        parts = (candidates[0].get("content") or {}).get("parts") or []
        text = "".join(p.get("text", "") for p in parts if p.get("text"))
        if not text:
            raise ModelUnavailable(
                f"google-key {index} {model} returned no content")
        usage = data.get("usageMetadata") or {}
        self._model_record(model_id, usage.get("totalTokenCount", 0))
        self._record_minute_call(model_id)
        return text, model_id

    # -- Google transport (delegates to the existing FreeGoogleRouter) -------
    def _google_generate(self, task, prompt, max_tokens, session, api_key):
        if self.google_router is None:
            raise ModelUnavailable("no Google router configured")
        payload = {"contents": [{"parts": [{"text": prompt}]}],
                   "generationConfig": {"temperature": 0, "candidateCount": 1,
                                        "maxOutputTokens": max_tokens}}
        # FreeGoogleRouter.request tries its configured models in budget
        # order and handles 429 (block + exclude bucket), 503 (pause) and
        # 404 (pause model 15 min + block) itself.
        data, used = self.google_router.request(
            task, payload, api="generate", session=session, api_key=api_key)
        candidates = data.get("candidates") or []
        if len(candidates) != 1 or candidates[0].get("finishReason") != "STOP":
            raise ModelUnavailable(f"google {used} incomplete generation")
        parts = candidates[0]["content"]["parts"]
        return "".join(p.get("text", "") for p in parts if p.get("text")), used

    # -- public interface -----------------------------------------------------
    def order_for(self, task):
        """Try-order for ``task``: the task's preference list (TASK_ORDERS)
        unless the router was constructed with an explicit order (pins /
        tests), which wins for every task. Unknown tasks fall back to the
        default (extract) order."""
        if self._explicit_order:
            return list(self.order)
        return list(self.task_orders.get(task, DEFAULT_ORDER))

    def _usage_aware_order(self, order):
        """Reorder the Google key-lane block within ``order`` by today's
        usage (least-used lane first), so load spreads across keys and
        no single key hits its cap first. Only the key lanes move, and
        only relative to each other: the within-lane model order (3.1
        first, 3.8-flash last) is preserved, the block stays where the
        static order puts it, and the provider-level order is untouched. Ties keep the static order.
        Any ledger failure falls back to the static order — ordering
        must never break a call.
        """
        key_models = [m for m in order
                      if self._pool.get(m, {}).get("provider") == "google-key"]
        if len(key_models) <= 1:
            return list(order)
        try:
            db = sqlite3.connect(self.db_path)
            try:
                used = {}
                for full_id in key_models:
                    row = db.execute(
                        "SELECT requests FROM groq_usage "
                        "WHERE day=? AND model=?",
                        (_pacific_day(), full_id)).fetchone()
                    used[full_id] = row[0] if row else 0
            finally:
                db.close()
        except Exception:
            return list(order)
        # Group by index (preserving the within-lane model order), sort
        # the lanes by (total calls today, first static position).
        lanes = []
        seen = {}
        for pos, full_id in enumerate(key_models):
            index = self._pool[full_id]["index"]
            if index not in seen:
                seen[index] = len(lanes)
                lanes.append([index, 0, pos, []])
            lanes[seen[index]][1] += used[full_id]
            lanes[seen[index]][3].append(full_id)
        lanes.sort(key=lambda lane: (lane[1], lane[2]))
        reordered = iter(m for lane in lanes for m in lane[3])
        return [next(reordered)
                if self._pool.get(m, {}).get("provider") == "google-key"
                else m for m in order]

    def generate_text(self, task, prompt, *, max_tokens=2048,
                      session=None, api_key=None, order=None):
        """Try the pool in the task's order for ``task`` (extract/match);
        return (text, model_id). Raises ModelUnavailable if every model
        fails. An explicit ``order`` (model pin) overrides the task order.
        An identical extract/match call served before within the cache
        TTL returns the cached reply without touching a model; market /
        grounding never consults the cache.
        """
        cached = self._cache_get(task, prompt, max_tokens)
        if cached is not None:
            text, used = cached
            self.history.append((task, used, True))
            return text, used
        tried = []
        if order is None and not self._explicit_order:
            # Spread the Google key lanes by today's usage (least-used
            # first); a pinned order is never reordered.
            order = self._usage_aware_order(self.order_for(task))
        for model in (order or self.order_for(task)):
            cfg = self._pool.get(model)
            if cfg is None or task not in cfg["tasks"]:
                continue
            tried.append(model)
            try:
                if cfg["provider"] == "cloudflare":
                    if not self._model_budget_left(model, task):
                        continue
                    text = self._cloudflare_chat(model, prompt, max_tokens)
                    self._cache_put(task, prompt, max_tokens, text, model)
                    self.history.append((task, model, True))
                    return text, model
                if cfg["provider"] in ("groq", "nvidia", "openrouter",
                                       "pollinations"):
                    if not self._model_budget_left(model, task):
                        continue
                    text = self._openai_chat(model, prompt, max_tokens)
                    self._cache_put(task, prompt, max_tokens, text, model)
                    self.history.append((task, model, True))
                    return text, model
                if cfg["provider"] == "google-key":
                    # Indexed Google key (G-01…G-07): the key reaches the
                    # host per-request via the connector surrogate; the
                    # workspace key (session/api_key) is never sent here.
                    # The returned id carries the key index, so the
                    # history and the ledger log which key served it.
                    if not self._model_budget_left(model, task):
                        continue
                    text, used = self._google_key_generate(
                        cfg, task, prompt, max_tokens)
                    self._cache_put(task, prompt, max_tokens, text, used)
                    self.history.append((task, used, True))
                    return text, used
                text, used = self._google_generate(
                    task, prompt, max_tokens, session, api_key)
                self._cache_put(task, prompt, max_tokens, text, used)
                self.history.append((task, used, True))
                return text, used
            except ModelUnavailable as exc:
                self.history.append((task, model, False))
                print(f"  [router] {task}: {model} unavailable ({exc}); "
                      "falling back")
                continue
            except Exception as exc:
                # Google router raises QuotaDeferred when all its models are
                # deferred; treat as "this provider exhausted", try the next
                # provider's models (the Google ones are already all tried
                # inside it, so break out of the Google entries).
                self.history.append((task, model, False))
                print(f"  [router] {task}: {model} failed ({exc}); falling back")
                continue
        raise ModelUnavailable(
            f"no model left for task {task} (tried: {', '.join(tried)})")

    def status(self):
        """Per-model budget snapshot (Groq ledger here; Google via its router)."""
        now = self.clock()
        rows = []
        for model in self.order:
            cfg = self._pool[model]
            if cfg["provider"] in ("groq", "nvidia", "openrouter",
                                   "cloudflare", "pollinations",
                                   "google-key"):
                db = sqlite3.connect(self.db_path)
                try:
                    row = db.execute("SELECT requests, tokens FROM groq_usage "
                                     "WHERE day=? AND model=?",
                                     (_pacific_day(), model)).fetchone()
                    used_req, used_tok = row or (0, 0)
                    if cfg["provider"] == "openrouter":
                        # The 50/day lane is shared across OpenRouter's
                        # free models: show the provider total here so
                        # the lane is visible, not just this model's share.
                        names = [m["model"] for m in OPENROUTER_MODELS]
                        shared = db.execute(
                            "SELECT COALESCE(SUM(requests),0) FROM groq_usage "
                            "WHERE day=? AND model IN (%s)" % ",".join(
                                "?" * len(names)),
                            (_pacific_day(), *names)).fetchone()
                        used_req = shared[0] if shared else 0
                finally:
                    db.close()
                row = {"provider": cfg["provider"], "model": model,
                       "rpd_used": used_req, "rpd_limit": cfg["rpd"],
                       "tokens_used": used_tok,
                       "tokens_limit": cfg["tpd"],
                       "blocked_until": self._model_blocked_until(model) or None}
                if cfg["provider"] == "google-key":
                    # Which key index this row belongs to, so a revocation
                    # traces to exactly one account.
                    row["key_index"] = cfg["index"]
                    row["key_revoked"] = self._key_index_revoked(cfg["index"])
                if cfg["provider"] == "openrouter":
                    # Show the reserve so the readout says which tasks
                    # can still spend the lane (match may spend to zero;
                    # extract stops at the reserve line).
                    row["reserve_rpd"] = OPENROUTER_RESERVE_RPD
                    row["reserve_tasks"] = list(OPENROUTER_RESERVE_TASKS)
                    row["rpd_usable_for_extract"] = max(
                        0, cfg["rpd"] - OPENROUTER_RESERVE_RPD - used_req)
                rows.append(row)
            else:
                rows.append({"provider": "google", "model": model,
                             "key_index": "current",
                             "blocked_until": self._model_blocked_until(model) or None,
                             "note": "budget enforced by FreeGoogleRouter ledger"})
        if self.google_router is not None:
            try:
                rows.append({"google_router_status":
                             self.google_router.status()})
            except Exception:
                pass
        # Per-index summary for the key lanes (no "model" key, like the
        # google_router_status row, so existing consumers ignore it
        # safely): revocation state and today's usage per index.
        rows.append({"google_key_indexes": self.key_index_status()})
        # Capability registry readout (2026-12-01): what each task can
        # use, the grounding reservation, and any order violations.
        # No "model" key, so existing consumers ignore it safely.
        if _capabilities is not None:
            try:
                summary = _capabilities.capabilities_summary()
                summary["order_violations"] = list(
                    getattr(self, "capability_violations", []))
                rows.append({"capabilities": summary})
            except Exception:
                pass
        return rows
