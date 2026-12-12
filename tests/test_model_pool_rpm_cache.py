"""RPM pacing + prompt/response cache for the model pool (owner
direction 2026-12-01; the recommended next build from the
restriction-avoidance investigation in the G-01..G-07 lanes build).

Gap 1 — RPM pacing: the declared per-minute caps (rpm 3 for Google
keys, 30 Groq, 20 OpenRouter, 1 Pollinations) were not enforced
pre-call; only daily RPD/TPD were checked. A model that already
served ``rpm`` calls in the last 60 s is now skipped exactly like a
daily-exhausted one, and the call falls through to the next
lane/provider. The window slides: 61 s later the lane serves again.

Gap 2 — cache: identical extract/match prompts re-ran the model every
time. A bounded (task, prompt-hash) cache with TTL now serves them
without a model call. Market/grounding never touches the cache.

Run: python3 -m unittest tests.test_model_pool_rpm_cache -v
from the host-tree root. No network, no keys, no live services: the
transport is stubbed and the clock is fake — ZERO real model calls.
"""
import sqlite3
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

from catalog.model_router import (
    CACHEABLE_TASKS, MODEL_CACHE_MAX_ENTRIES, MODEL_CACHE_TTL_SECONDS,
    ModelUnavailable, MultiProviderRouter,
)

GROQ_120B = "openai/gpt-oss-120b"
GROQ_20B = "openai/gpt-oss-20b"
G01_LITE = "G-01/gemini-3.5-flash-lite"
G02_LITE = "G-02/gemini-3.5-flash-lite"
POLLINATIONS = "openai-fast"


class _FakeTransports:
    """Patch a router's transports: only ``live`` models answer; the rest
    raise ModelUnavailable. Mirrors the real transports: a successful
    call records its daily usage AND its minute-window call, so RPM
    pacing sees exactly what production sees."""

    def __init__(self, router, live):
        self.router = router
        self.live = set(live)
        self.attempts = []  # (kind, model) in try order
        self._patchers = []

    def __enter__(self):
        def openai_chat(model, prompt, max_tokens):
            self.attempts.append(("openai", model))
            if model in self.live:
                self.router._model_record(model, 100)
                self.router._record_minute_call(model)
                return '{"ok": true}'
            raise ModelUnavailable(f"{model} down (test)")

        def cloudflare_chat(model, prompt, max_tokens):
            self.attempts.append(("cloudflare", model))
            if model in self.live:
                self.router._model_record(model, 100)
                self.router._record_minute_call(model)
                return '{"ok": true}'
            raise ModelUnavailable(f"{model} down (test)")

        def google_generate(task, prompt, max_tokens, session, api_key):
            self.attempts.append(("google", task))
            if "google" in self.live:
                return '{"ok": true}', "gemini-3.5-flash-lite"
            raise ModelUnavailable("google down (test)")

        def google_key_generate(cfg, task, prompt, max_tokens):
            self.attempts.append(("google-key", cfg["model"]))
            if cfg["index"] in self.live:
                self.router._model_record(cfg["model"], 100)
                self.router._record_minute_call(cfg["model"])
                return '{"ok": true}', cfg["model"]
            raise ModelUnavailable(f"{cfg['model']} down (test)")

        self._patchers = [
            patch.object(self.router, "_openai_chat", openai_chat),
            patch.object(self.router, "_cloudflare_chat", cloudflare_chat),
            patch.object(self.router, "_google_generate", google_generate),
            patch.object(self.router, "_google_key_generate",
                         google_key_generate),
        ]
        for patcher in self._patchers:
            patcher.start()
        return self

    def __exit__(self, *exc):
        for patcher in self._patchers:
            patcher.stop()
        return False


class RouterFixture(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.db_path = str(Path(self.temp.name) / 'router.sqlite')
        # Fake clock: RPM window and cache TTL both read router.clock().
        self.now = 1_700_000_000.0
        self.router_obj = None

    def router(self, **kwargs):
        self.router_obj = MultiProviderRouter(
            None, db_path=self.db_path, clock=lambda: self.now, **kwargs)
        return self.router_obj

    def seed_minute_calls(self, router, model, count):
        for _ in range(count):
            router._record_minute_call(model)

    def cache_rows(self, router):
        db = sqlite3.connect(router.db_path)
        try:
            return db.execute(
                "SELECT COUNT(*) FROM model_response_cache").fetchone()[0]
        finally:
            db.close()


class RpmTests(RouterFixture):
    def test_rpm_limits_are_declared_in_config(self):
        # The caps pacing enforces come from the pool config itself.
        from catalog.model_router import (
            GOOGLE_KEY_MODELS, GROQ_MODELS, OPENROUTER_MODELS,
            POLLINATIONS_MODELS,
        )
        self.assertEqual(
            {m["model"]: m["rpm"] for m in GROQ_MODELS},
            {GROQ_120B: 30, "openai/gpt-oss-20b": 30,
             "qwen/qwen3.8-27b": 30})
        # Per-model RPM: 3.1-flash-lite's verified 12, the rest 3.
        self.assertEqual(
            {m["model"].split("/", 1)[1]: m["rpm"]
             for m in GOOGLE_KEY_MODELS if m["model"].startswith("G-01/")},
            {"gemini-3.1-flash-lite": 12, "gemini-3.5-flash-lite": 3,
             "gemini-3.6-flash": 3, "gemini-4-hydrogen": 3,
             "gemini-3.8-flash": 3})
        self.assertTrue(all(m["rpm"] == 20 for m in OPENROUTER_MODELS))
        self.assertEqual(POLLINATIONS_MODELS[0]["rpm"], 1)

    def test_burst_past_rpm_blocks_and_falls_through(self):
        # 30 Groq-120b calls already served in the last minute (rpm 30):
        # the lane is skipped — never attempted — and the call falls
        # through to Groq-20b, the next lane. This is the multi-provider
        # fallback triggering on the RPM block, not just on 429s.
        router = self.router()
        self.seed_minute_calls(router, GROQ_120B, 30)
        self.assertEqual(router._rpm_used(GROQ_120B), 30)
        with _FakeTransports(router, {GROQ_120B, GROQ_20B}) as fake:
            _text, used = router.generate_text(
                "extract", '{"test": true}',
                order=[GROQ_120B, GROQ_20B])
        self.assertEqual(used, GROQ_20B)
        self.assertEqual(fake.attempts, [("openai", GROQ_20B)])

    def test_rpm_below_limit_still_serves(self):
        # 29/30 in the window: the lane still serves.
        router = self.router()
        self.seed_minute_calls(router, GROQ_120B, 29)
        with _FakeTransports(router, {GROQ_120B, GROQ_20B}) as fake:
            _text, used = router.generate_text(
                "extract", '{"test": true}',
                order=[GROQ_120B, GROQ_20B])
        self.assertEqual(used, GROQ_120B)
        self.assertEqual(fake.attempts, [("openai", GROQ_120B)])

    def test_real_burst_of_rpm_then_blocked(self):
        # End to end through the (stubbed) transport: 30 real served
        # calls, each recording its minute call, then the 31st call in
        # the same minute falls through to the next lane.
        router = self.router()
        with _FakeTransports(router, {GROQ_120B, GROQ_20B}) as fake:
            for i in range(30):
                _text, used = router.generate_text(
                    "extract", '{"n": %d}' % i,
                    order=[GROQ_120B, GROQ_20B])
                self.assertEqual(used, GROQ_120B)
            _text, used = router.generate_text(
                "extract", '{"n": 30}', order=[GROQ_120B, GROQ_20B])
        self.assertEqual(used, GROQ_20B)
        self.assertEqual(fake.attempts[-1], ("openai", GROQ_20B))
        self.assertEqual(len([a for a in fake.attempts
                              if a == ("openai", GROQ_120B)]), 30)

    def test_window_slides_then_lane_serves_again(self):
        # Same 30-call burst, then 61 s pass: the window slid, the
        # lane is unblocked and serves again.
        router = self.router()
        self.seed_minute_calls(router, GROQ_120B, 30)
        self.now += 61
        self.assertEqual(router._rpm_used(GROQ_120B), 0)
        with _FakeTransports(router, {GROQ_120B, GROQ_20B}) as fake:
            _text, used = router.generate_text(
                "extract", '{"test": true}',
                order=[GROQ_120B, GROQ_20B])
        self.assertEqual(used, GROQ_120B)
        self.assertEqual(fake.attempts, [("openai", GROQ_120B)])

    def test_google_key_lane_rpm_3_blocks_and_slides(self):
        # A key lane's rpm is 3: three served calls block G-01, the
        # call falls through to G-02, and 61 s later G-01 serves again.
        router = self.router()
        self.seed_minute_calls(router, G01_LITE, 3)
        with _FakeTransports(router, {"G-01", "G-02"}) as fake:
            _text, used = router.generate_text(
                "extract", '{"test": true}', order=[G01_LITE, G02_LITE])
        self.assertEqual(used, G02_LITE)
        self.assertEqual(fake.attempts, [("google-key", G02_LITE)])
        self.now += 61
        # A different prompt: the first phase's reply was cached, and a
        # cache hit would (correctly) return G-02 without a model call.
        with _FakeTransports(router, {"G-01", "G-02"}) as fake:
            _text, used = router.generate_text(
                "extract", '{"test": 2}', order=[G01_LITE, G02_LITE])
        self.assertEqual(used, G01_LITE)
        self.assertEqual(fake.attempts, [("google-key", G01_LITE)])

    def test_pollinations_rpm_1_blocks(self):
        # Pollinations rpm is 1: one served call blocks it for the
        # minute and the call falls through.
        router = self.router()
        self.seed_minute_calls(router, POLLINATIONS, 1)
        with _FakeTransports(router, {GROQ_20B}) as fake:
            _text, used = router.generate_text(
                "extract", '{"test": true}',
                order=[POLLINATIONS, GROQ_20B])
        self.assertEqual(used, GROQ_20B)
        self.assertEqual(fake.attempts, [("openai", GROQ_20B)])

    def test_daily_seed_does_not_count_toward_rpm(self):
        # _model_record seeds daily usage (the reserve/order tests do
        # this): a daily seed must NOT block the lane for the minute.
        # 49 daily records, zero minute calls → the lane still serves.
        router = self.router()
        for _ in range(49):
            router._model_record(GROQ_120B, 100)
        self.assertEqual(router._rpm_used(GROQ_120B), 0)
        with _FakeTransports(router, {GROQ_120B}) as fake:
            _text, used = router.generate_text(
                "extract", '{"test": true}', order=[GROQ_120B])
        self.assertEqual(used, GROQ_120B)
        self.assertEqual(fake.attempts, [("openai", GROQ_120B)])


class CacheTests(RouterFixture):
    def test_identical_prompt_is_cache_hit_with_no_model_call(self):
        router = self.router()
        with _FakeTransports(router, {GROQ_120B}) as fake:
            text1, used1 = router.generate_text(
                "extract", '{"test": true}')
            text2, used2 = router.generate_text(
                "extract", '{"test": true}')
        self.assertEqual((text1, used1), ('{"ok": true}', GROQ_120B))
        self.assertEqual((text2, used2), ('{"ok": true}', GROQ_120B))
        # One transport attempt total: the second call never ran a model.
        self.assertEqual(fake.attempts, [("openai", GROQ_120B)])
        self.assertEqual(self.cache_rows(router), 1)

    def test_cache_hit_returns_the_serving_model(self):
        # The first call falls through to Groq-20b (120b down); the
        # cached reply still says 20b served it, with no new attempt.
        router = self.router()
        with _FakeTransports(router, {GROQ_20B}) as fake:
            _text, used1 = router.generate_text(
                "extract", '{"test": true}')
            _text, used2 = router.generate_text(
                "extract", '{"test": true}')
        self.assertEqual(used1, GROQ_20B)
        self.assertEqual(used2, GROQ_20B)
        self.assertEqual(fake.attempts, [("openai", GROQ_120B),
                                         ("openai", GROQ_20B)])

    def test_different_prompt_is_cache_miss(self):
        router = self.router()
        with _FakeTransports(router, {GROQ_120B}) as fake:
            router.generate_text("extract", '{"test": true}')
            router.generate_text("extract", '{"test": false}')
        self.assertEqual(len(fake.attempts), 2)
        self.assertEqual(self.cache_rows(router), 2)

    def test_cache_key_includes_task_and_max_tokens(self):
        # Same prompt, different task or different token budget: three
        # separate model calls, no false hit.
        router = self.router()
        with _FakeTransports(router, {GROQ_120B}) as fake:
            router.generate_text("extract", '{"test": true}')
            router.generate_text("match", '{"test": true}')
            router.generate_text("extract", '{"test": true}',
                                 max_tokens=100)
        self.assertEqual(len(fake.attempts), 3)
        self.assertEqual(self.cache_rows(router), 3)

    def test_cache_hit_within_ttl_then_miss_after_expiry(self):
        router = self.router()
        with _FakeTransports(router, {GROQ_120B}) as fake:
            router.generate_text("extract", '{"test": true}')
            self.assertEqual(len(fake.attempts), 1)
            # Just inside the TTL: still a hit.
            self.now += MODEL_CACHE_TTL_SECONDS - 10
            router.generate_text("extract", '{"test": true}')
            self.assertEqual(len(fake.attempts), 1)
            # Past the TTL: a miss, the model runs again.
            self.now += 11
            router.generate_text("extract", '{"test": true}')
            self.assertEqual(len(fake.attempts), 2)

    def test_cache_never_serves_market_or_grounding(self):
        # A market call never consults or populates the cache: it
        # raises (no pool model serves market), leaves no row, and the
        # same prompt afterwards still misses as an extract call.
        router = self.router()
        with _FakeTransports(router, {GROQ_120B}) as fake:
            with self.assertRaises(ModelUnavailable):
                router.generate_text("market", '{"test": true}')
            self.assertEqual(fake.attempts, [])
            self.assertEqual(self.cache_rows(router), 0)
            self.assertIsNone(
                router._cache_get("market", '{"test": true}', 2048))
            _text, used = router.generate_text(
                "extract", '{"test": true}')
        self.assertEqual(used, GROQ_120B)
        self.assertEqual(fake.attempts, [("openai", GROQ_120B)])
        self.assertEqual(self.cache_rows(router), 1)

    def test_cache_only_covers_extract_and_match(self):
        self.assertEqual(set(CACHEABLE_TASKS), {"extract", "match"})

    def test_cache_bounded_evicts_oldest(self):
        # Small bound via patch: 7 stored, only the 5 newest survive.
        router = self.router()
        with patch("catalog.model_router.MODEL_CACHE_MAX_ENTRIES", 5):
            for i in range(7):
                router._cache_put("extract", '{"n": %d}' % i, 2048,
                                  '{"ok": true}', GROQ_120B)
        self.assertEqual(self.cache_rows(router), 5)
        self.assertIsNone(
            router._cache_get("extract", '{"n": 0}', 2048))
        self.assertIsNone(
            router._cache_get("extract", '{"n": 1}', 2048))
        self.assertIsNotNone(
            router._cache_get("extract", '{"n": 6}', 2048))

    def test_cache_put_never_breaks_the_call(self):
        # A cache write failure (e.g. a read-only DB) must not break
        # the reply that just succeeded: _cache_put swallows it.
        router = self.router()
        with patch.object(router, "_cache_key",
                          side_effect=RuntimeError("boom")):
            router._cache_put("extract", '{"test": true}', 2048,
                              '{"ok": true}', GROQ_120B)
        self.assertEqual(self.cache_rows(router), 0)


if __name__ == '__main__':
    unittest.main()
