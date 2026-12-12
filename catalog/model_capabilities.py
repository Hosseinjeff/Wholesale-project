"""Capability registry for MolaviSale's model pool.

Single source of truth for what each model / service can actually do.
The router's per-task try-orders and the /pipeline/model-status readout
are validated against this registry (see ``validate_pool``), so a model
is never routed to a task it cannot serve.

Why this exists (owner direction 2026-12-01, voice call): the 7 new
Google API keys (G-01..G-07) were given to pool the FREE tier 8x over —
8 different AI Studio accounts, each with its own quota — and the owner
expected that to cover GROUNDING for regular-price verification
(~20 Gemini 2.5 grounded calls per account per day, ~160 total).
Re-tested 2026-12-01 (22 grounded calls, all 7 keys): grounding works
on NONE of the new keys. The entire Gemini 2.x family is retired for
new users (2.5-flash / 2.5-flash-lite / 2.0-flash all 404 "no longer
available to new users"), and the models that DO serve on new accounts
(3.5-flash-lite) gate grounding behind billing (429 "check your plan
and billing details") — free-tier keys get 0 grounding, not a daily
allowance. Full record:
hidden_files/google-grounding-retest-2026-12-01.md.

So the manager records REAL capabilities, not assumed ones:
- Grounding (task 'market') is ONLY gemini-2.5-flash on the workspace
  key, ~16 grounded prompts/day. It is NOT in the pool and never goes
  through the router (gemini.py grounded_generate). No new key expands
  it. The only ways to get more grounding are a billing-enabled Google
  Cloud project (costs money — owner decision) or an older Google
  account created before the 2.5 retirement that still has 2.5-flash.
- The 8x pooling IS real for extract/match: the 7 new keys + the
  workspace key each carry their own quota for those tasks, and the
  router spreads work across them (least-used lane first).

Each entry carries: provider, model (the pool id), the tasks it serves,
the capability flags (``grounds``, ``reasons``, ``deterministic``),
its quota/limits and what scopes them, and the evidence for the claim.
``validate_pool`` checks a router pool + task orders against this
registry and returns violations (never raises — the live tick must
never break on a registry drift; tests assert zero violations).
"""

# Tasks the pipeline uses. 'market' is the grounded market search
# (grounding); 'embed' is embedding (Google-only). The router serves
# extract/match; grounding never goes through the router.
TASK_EXTRACT = "extract"
TASK_MATCH = "match"
TASK_MARKET = "market"
TASK_EMBED = "embed"
ALL_TASKS = (TASK_EXTRACT, TASK_MATCH, TASK_MARKET, TASK_EMBED)

# Indexed Google API keys (owner key-indexing plan 2026-12-01). Each
# additional Google account gets its own index and its own Secure Vault
# entry (connector custom.google-g<NN>). A lane is extract/match ONLY —
# never grounding, never gemini-2.5-flash (see the module docstring).
# To add a key: one entry here (index + connector); the pool entries,
# the orders and the status readout follow from the router's
# GOOGLE_KEY_LANES, which must match this list (validate_pool checks).
GOOGLE_KEY_INDEXES = [
    {"index": "G-01", "connector": "custom.google-g1"},
    {"index": "G-02", "connector": "custom.google-g2"},
    {"index": "G-03", "connector": "custom.google-g3"},
    {"index": "G-04", "connector": "custom.google-g4"},
    {"index": "G-05", "connector": "custom.google-g5"},
    {"index": "G-06", "connector": "custom.google-g6"},
    {"index": "G-07", "connector": "custom.google-g7"},
]
# Order inside a lane is the try-order: 3.1 first (verified 2026-12-05
# liveness test: 1-2 s, workspace config rpm 12 / rpd 450 — 9x the 3.5
# lane), 3.5 second (proven lane), 3.6 and 4-hydrogen next (fast live
# probes, provisional budgets), 3.8 last (17-55 s per call).
GOOGLE_KEY_MODELS = ["gemini-3.1-flash-lite", "gemini-3.5-flash-lite",
                     "gemini-3.6-flash", "gemini-4-hydrogen",
                     "gemini-3.8-flash"]
# Per-model guardrails for a key lane (mirrors the workspace lane's
# verified config for the same model; the provider's 429 is the binding
# limit). A lane's per-key rpd_limit is the sum over its models.
GOOGLE_KEY_BUDGET = {"rpm": 3, "tpm": 50000, "rpd": 50, "tpd": 200000}
# Per-model overrides (verified 2026-12-05 liveness test,
# hidden_files/model-liveness-test-2026-12-05.md): 3.1's workspace
# config is verified (rpm 12, tpm 200000, rpd 450); 3.6 and 4-hydrogen
# have no verified budget — they use the provisional same-as-3.8
# guardrails above pending live 429s.
GOOGLE_KEY_MODEL_BUDGETS = {
    "gemini-3.1-flash-lite": {"rpm": 12, "tpm": 200000, "rpd": 450,
                              "tpd": 200000},
}
# Reasoning key-lane models (verified 2026-12-05): 3.6-flash and
# 4-hydrogen spend ~60 thinking tokens before answering
# (thoughtsTokenCount in usageMetadata), so the transport floors their
# max_tokens at 256 — the "reasons" flag on their registry entries.
GOOGLE_KEY_REASONING_MODELS = frozenset({"gemini-3.6-flash",
                                         "gemini-4-hydrogen"})

# The grounding reservation, as data. gemini-2.5-flash is the only free
# model that grounds, and only on the workspace (project's own) key:
# ~16 grounded prompts/day, resets 11:30 Tehran. It is NOT a pool
# model — it never appears in an extract/match order, and grounding
# never goes through the router (gemini.py grounded_generate, task
# 'market', pinned to this model). The 7 indexed keys do NOT ground.
GROUNDING = {
    "provider": "google",
    "model": "gemini-2.5-flash",
    "key": "workspace",
    "tasks": [TASK_MARKET],
    "grounds": True,
    "rpd_limit": 16,
    "quota_scope": "per-account (workspace key only)",
    "evidence": (
        "Live probe 2026-11-30: only 2.5-flash grounds (200 + "
        "groundingMetadata) on this project's free tier. Re-test "
        "2026-12-01 (22 calls): 2.5-flash / 2.5-flash-lite / 2.0-flash "
        "404 on G-01..G-07 ('no longer available to new users'); "
        "3.5-flash-lite + grounding 429 billing-gated. "
        "hidden_files/google-grounding-retest-2026-12-01.md"),
}

# Embedding is Google-only and is not a pool task.
EMBEDDING = {
    "provider": "google",
    "model": "gemini-embedding-001",
    "key": "workspace",
    "tasks": [TASK_EMBED],
    "grounds": False,
    "evidence": "Pool doc: 'embed' is Google-only (EMBED_MODEL).",
}


def _entry(provider, model, tasks, grounds=False, reasons=False,
           deterministic=True, rpm=None, tpm=None, rpd=None, tpd=None,
           quota_scope=None, key=None, connector=None, notes=""):
    return {
        "provider": provider, "model": model, "tasks": list(tasks),
        "grounds": bool(grounds), "reasons": bool(reasons),
        "deterministic": bool(deterministic),
        "rpm": rpm, "tpm": tpm, "rpd": rpd, "tpd": tpd,
        "quota_scope": quota_scope, "key": key, "connector": connector,
        "notes": notes,
    }


# --- Pool models: extract / match -------------------------------------
# Quotas mirror catalog/model_router.py (the transport config); this
# registry is the capability record, the router stays the transport
# authority. "reasons" marks models that spend output tokens reasoning
# before answering (preferred for judgment/match; the transport floors
# them at 256 max_tokens). "deterministic" is False only for
# Pollinations, whose output is never trusted without validation.
CAPABILITIES = [
    # Groq (free tier: ~30 RPM / 1,000 RPD / 200k TPD per model).
    # gpt-oss and qwen3 are reasoning models; the router caps Groq
    # output at 8192 (no 256 floor — Groq handles small budgets).
    _entry("groq", "openai/gpt-oss-120b", [TASK_EXTRACT, TASK_MATCH],
           reasons=True, rpm=30, tpm=8000, rpd=1000, tpd=200000,
           quota_scope="per-model",
           notes="Strongest lane; first for extract and match."),
    _entry("groq", "openai/gpt-oss-20b", [TASK_EXTRACT, TASK_MATCH],
           reasons=True, rpm=30, tpm=8000, rpd=1000, tpd=200000,
           quota_scope="per-model"),
    _entry("groq", "qwen/qwen3.8-27b", [TASK_EXTRACT, TASK_MATCH],
           reasons=True, rpm=30, tpm=8000, rpd=1000, tpd=200000,
           quota_scope="per-model",
           notes="Rejects max_tokens above its max completion length; "
                 "router caps Groq output at 8192."),
    # NVIDIA NIM (free tier: ~40 RPM / ~10,000 RPD per account).
    # minimax reasons (floored at 256); glm is the flash-class fallback.
    _entry("nvidia", "minimaxai/minimax-m3.1-flash",
           [TASK_EXTRACT, TASK_MATCH],
           reasons=True, rpm=40, tpm=8000, rpd=10000, tpd=2000000,
           quota_scope="per-account",
           notes="Reasons before answering; never call below 256 "
                 "max_tokens (transport floors it)."),
    _entry("nvidia", "z-ai/glm-5.3-flash", [TASK_EXTRACT, TASK_MATCH],
           rpm=40, tpm=8000, rpd=10000, tpd=2000000,
           quota_scope="per-account"),
    # OpenRouter (free: 50 requests/day and 20 RPM, SHARED across all
    # its free models — rpd is the provider cap, enforced as a shared
    # total, not per model). Both wired models reason (floored at 256).
    # The last 10 of the shared 50/day are reserved for 'match' only.
    _entry("openrouter", "nvidia/nemotron-3.5-lightning:free",
           [TASK_EXTRACT, TASK_MATCH],
           reasons=True, rpm=20, tpm=8000, rpd=50, tpd=2000000,
           quota_scope="shared across provider free models",
           notes="Reserve: last 10 of the shared 50/day for 'match' "
                 "only; extract stops at the reserve line."),
    _entry("openrouter", "liquid/lfm-3-1.7b:free",
           [TASK_EXTRACT, TASK_MATCH],
           reasons=True, rpm=20, tpm=8000, rpd=50, tpd=2000000,
           quota_scope="shared across provider free models",
           notes="Reserve: last 10 of the shared 50/day for 'match' "
                 "only; extract stops at the reserve line."),
    # Cloudflare Workers AI (free: 10,000 Neurons/day per account).
    # ~0.257 neurons for a 40-token call, so the budget is effectively
    # unreachable at pipeline volumes; rpd/tpd are guardrails only.
    _entry("cloudflare", "@cf/meta/llama-3.1-8b-fast-v2",
           [TASK_EXTRACT, TASK_MATCH],
           rpm=30, tpm=8000, rpd=10000, tpd=2000000,
           quota_scope="per-account (10,000 Neurons/day)",
           notes="Does not reason (no 256 floor). Neuron budget "
                 "effectively unreachable; rpd/tpd are guardrails."),
    # Pollinations (keyless, LAST resort). Free Classic: 1 req/45s and
    # 100 replies/day per egress IP (shared here, often already spent).
    # Ignores temperature, so its output is never trusted without the
    # deterministic JSON validation the callers apply.
    _entry("pollinations", "openai-fast", [TASK_EXTRACT, TASK_MATCH],
           deterministic=False, rpm=1, rpd=100, tpd=150000,
           quota_scope="per egress IP (shared)",
           notes="LAST resort only. Non-deterministic; never trusted "
                 "without validation. Reply capped at 1500 tokens."),
    # Google workspace key (the project's own key). Budget is enforced
    # inside FreeGoogleRouter (google_quota.py), so rpm/tpm/rpd/tpd
    # are None here — the router does not double-enforce them.
    # gemma-4-26b was REMOVED 2026-12-05: it 404s for this project's
    # key (probed 2026-11-30, confirmed twice in the 2026-12-05
    # liveness test) and wasted a fallback step on every Google-lane
    # exhaustion. 3.1-flash-lite is first: verified 2026-12-05 (200 in
    # 1.9 s on the workspace key; Railway GOOGLE_FREE_MODELS lists it
    # qualified, rpm 12 / rpd 450).
    _entry("google", "gemini-3.1-flash-lite", [TASK_EXTRACT, TASK_MATCH],
           key="workspace",
           notes="Workspace-key Google slot; budget enforced by "
                 "FreeGoogleRouter ledger. Verified 2026-12-05: 200 in "
                 "1.9 s; Railway config rpm 12 / rpd 450."),
    _entry("google", "gemini-3.5-flash-lite", [TASK_EXTRACT, TASK_MATCH],
           key="workspace",
           notes="Workspace-key Google slot; budget enforced by "
                 "FreeGoogleRouter ledger."),
]

# Indexed Google key lanes (G-01..G-07): one entry per (index, model).
# Extract/match ONLY — never grounding, never gemini-2.5-flash.
for _lane in GOOGLE_KEY_INDEXES:
    for _model in GOOGLE_KEY_MODELS:
        _budget = GOOGLE_KEY_MODEL_BUDGETS.get(_model, GOOGLE_KEY_BUDGET)
        CAPABILITIES.append(_entry(
            "google-key", f"{_lane['index']}/{_model}",
            [TASK_EXTRACT, TASK_MATCH],
            reasons=_model in GOOGLE_KEY_REASONING_MODELS,
            rpm=_budget["rpm"], tpm=_budget["tpm"],
            rpd=_budget["rpd"], tpd=_budget["tpd"],
            quota_scope="per-account (this key only)",
            key=_lane["index"], connector=_lane["connector"],
            notes="Indexed key lane; overflow only (after the workspace "
                  "Google slots). Never grounds, never 2.5-flash."))

# The grounding reservation and embedding, as registry entries (not
# pool models — they never appear in an extract/match order).
GROUNDING_ENTRY = dict(GROUNDING, reasons=False, deterministic=True,
                       rpm=None, tpm=None, tpd=None)
EMBEDDING_ENTRY = dict(EMBEDDING, reasons=False, deterministic=True,
                       rpm=None, tpm=None, rpd=None, tpd=None)

# Every model the registry knows, keyed by pool id.
BY_MODEL = {e["model"]: e for e in CAPABILITIES}
BY_MODEL[GROUNDING["model"]] = GROUNDING_ENTRY
BY_MODEL[EMBEDDING["model"]] = EMBEDDING_ENTRY


def models_for_task(task):
    """Pool-model ids that can serve ``task``, in registry order.

    Grounding ('market') is NOT a pool task: it returns only the
    reserved grounding model. 'embed' returns only the embedding
    model. Unknown tasks return [].
    """
    if task == TASK_MARKET:
        return [GROUNDING["model"]]
    if task == TASK_EMBED:
        return [EMBEDDING["model"]]
    return [e["model"] for e in CAPABILITIES if task in e["tasks"]]


def grounding_models():
    """Models that can do Google Search grounding: exactly one.

    gemini-2.5-flash on the workspace key only. The indexed keys
    (G-01..G-07) do not ground — the 2.x family is retired for new
    users and grounding is billing-gated on the models that do serve.
    """
    return [GROUNDING["model"]]


def validate_pool(pool, task_orders):
    """Check a router pool + task orders against this registry.

    ``pool`` maps pool id -> config dict with at least ``tasks`` (and
    ``provider`` for the lane checks); ``task_orders`` maps task ->
    ordered list of pool ids. Returns a list of violation strings
    (empty = the router matches the registry). Never raises: a bad
    shape is reported as a violation, not an exception, so the live
    tick can log it and carry on.

    Checks: every pool model is registered; every pool model's tasks
    match the registry; every model in a task order is registered for
    that task; no grounding-only model in an extract/match order; the
    indexed key lanes match GOOGLE_KEY_INDEXES x GOOGLE_KEY_MODELS;
    the grounding model serves 'market' only and never appears in an
    extract/match order.
    """
    violations = []
    if not isinstance(pool, dict) or not isinstance(task_orders, dict):
        return ["pool/task_orders are not dicts"]
    for model, cfg in pool.items():
        entry = BY_MODEL.get(model)
        if entry is None:
            violations.append(f"pool model not in registry: {model}")
            continue
        cfg_tasks = (cfg or {}).get("tasks")
        if sorted(cfg_tasks or []) != sorted(entry["tasks"]):
            violations.append(
                f"{model}: router tasks {sorted(cfg_tasks or [])} != "
                f"registry tasks {sorted(entry['tasks'])}")
        if entry["provider"] == "google-key":
            # The lane id must be "<index>/<model>" for a known index.
            index = model.split("/", 1)[0] if "/" in model else ""
            known = {lane["index"] for lane in GOOGLE_KEY_INDEXES}
            if index not in known:
                violations.append(
                    f"{model}: unknown google-key index {index!r}")
    for task, order in task_orders.items():
        if task not in ALL_TASKS:
            violations.append(f"unknown task in orders: {task!r}")
            continue
        for model in (order or []):
            entry = BY_MODEL.get(model)
            if entry is None:
                violations.append(
                    f"order {task!r} lists unregistered model: {model}")
            elif task not in entry["tasks"]:
                violations.append(
                    f"order {task!r} lists {model}, which serves "
                    f"{entry['tasks']}, not {task!r}")
    # The grounding model must never be routed to extract/match.
    for task in (TASK_EXTRACT, TASK_MATCH):
        if GROUNDING["model"] in (task_orders.get(task) or []):
            violations.append(
                f"grounding model {GROUNDING['model']} in {task!r} order "
                "(reserved for 'market' only)")
    # The indexed lanes must match the registry exactly.
    expected_lanes = {f"{lane['index']}/{m}"
                      for lane in GOOGLE_KEY_INDEXES
                      for m in GOOGLE_KEY_MODELS}
    actual_lanes = {m for m, cfg in pool.items()
                    if (cfg or {}).get("provider") == "google-key"}
    for missing in sorted(expected_lanes - actual_lanes):
        violations.append(f"registry key lane missing from pool: {missing}")
    for extra in sorted(actual_lanes - expected_lanes):
        violations.append(f"pool key lane not in registry: {extra}")
    return violations


def capabilities_summary():
    """Status-ready summary of the registry (no live calls, pure data).

    Per task: the models that can serve it (registry order). Plus the
    grounding reservation (model, key, daily cap, and why the indexed
    keys do not ground) and the embedding model. /pipeline/model-status
    surfaces this, so an operator sees what each need can use before
    it blocks work.
    """
    return {
        "tasks": {task: models_for_task(task) for task in ALL_TASKS},
        "grounding": {
            "model": GROUNDING["model"],
            "key": GROUNDING["key"],
            "rpd_limit": GROUNDING["rpd_limit"],
            "grounds": True,
            "note": (
                "Only the workspace key's gemini-2.5-flash grounds. "
                "The indexed keys (G-01..G-07) do not: Gemini 2.x is "
                "retired for new users (404) and grounding on the "
                "models that do serve is billing-gated (429). "
                "Re-tested 2026-12-01, 22 calls, 0 grounding."),
        },
        "embedding": {
            "model": EMBEDDING["model"],
            "key": EMBEDDING["key"],
        },
        "google_key_indexes": [lane["index"] for lane in GOOGLE_KEY_INDEXES],
        "providers": sorted({e["provider"] for e in CAPABILITIES}),
    }
