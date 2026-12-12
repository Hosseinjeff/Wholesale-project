"""Model pool management: capability-aware per-task orders, cap-aware
ordering, the OpenRouter reserve, and the usage-vs-cap readout (owner
direction 2026-12-01).

Demand (measured 2026-12-01, phase1-measurement.md): the live tick is
~150 verdicts/day (router task 'extract', judgment) plus ~6 supplier
extractions/day; 'match' has no live call sites (offline judgment
batches only); grounding is ~5/day against a ~16/day cap. The only
extract/match lane demand can exhaust is OpenRouter's shared 50/day.

Run: python3 -m unittest tests.test_model_pool_management -v
from the host-tree root. No network, no keys, no live services.
"""
import os
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

from catalog.google_quota import configured_model_budgets  # noqa: F401  (re-export guard)
from catalog.model_router import (
    DEFAULT_ORDER, GOOGLE_MODELS, TASK_ORDERS, ModelUnavailable,
    MultiProviderRouter,
)

GROQ_120B = "openai/gpt-oss-120b"
GROQ_20B = "openai/gpt-oss-20b"
QWEN = "qwen/qwen3.8-27b"
NIM_MINIMAX = "minimaxai/minimax-m3.1-flash"
NIM_GLM = "z-ai/glm-5.3-flash"
CLOUDFLARE = "@cf/meta/llama-3.1-8b-fast-v2"
GOOGLE_31 = "gemini-3.1-flash-lite"
GOOGLE_LITE = "gemini-3.5-flash-lite"
# Indexed Google keys (owner key-indexing plan 2026-12-01): each lane is
# "<index>/<model>" and sits right after the workspace Google slots.
G01_31 = "G-01/gemini-3.1-flash-lite"
G01_LITE = "G-01/gemini-3.5-flash-lite"
G01_36 = "G-01/gemini-3.6-flash"
G01_H2 = "G-01/gemini-4-hydrogen"
G01_38 = "G-01/gemini-3.8-flash"
G02_31 = "G-02/gemini-3.1-flash-lite"
G02_LITE = "G-02/gemini-3.5-flash-lite"
G02_36 = "G-02/gemini-3.6-flash"
G02_H2 = "G-02/gemini-4-hydrogen"
G02_38 = "G-02/gemini-3.8-flash"
G03_31 = "G-03/gemini-3.1-flash-lite"
G03_LITE = "G-03/gemini-3.5-flash-lite"
G03_36 = "G-03/gemini-3.6-flash"
G03_H2 = "G-03/gemini-4-hydrogen"
G03_38 = "G-03/gemini-3.8-flash"
G04_31 = "G-04/gemini-3.1-flash-lite"
G04_LITE = "G-04/gemini-3.5-flash-lite"
G04_36 = "G-04/gemini-3.6-flash"
G04_H2 = "G-04/gemini-4-hydrogen"
G04_38 = "G-04/gemini-3.8-flash"
G05_31 = "G-05/gemini-3.1-flash-lite"
G05_LITE = "G-05/gemini-3.5-flash-lite"
G05_36 = "G-05/gemini-3.6-flash"
G05_H2 = "G-05/gemini-4-hydrogen"
G05_38 = "G-05/gemini-3.8-flash"
G06_31 = "G-06/gemini-3.1-flash-lite"
G06_LITE = "G-06/gemini-3.5-flash-lite"
G06_36 = "G-06/gemini-3.6-flash"
G06_H2 = "G-06/gemini-4-hydrogen"
G06_38 = "G-06/gemini-3.8-flash"
G07_31 = "G-07/gemini-3.1-flash-lite"
G07_LITE = "G-07/gemini-3.5-flash-lite"
G07_36 = "G-07/gemini-3.6-flash"
G07_H2 = "G-07/gemini-4-hydrogen"
G07_38 = "G-07/gemini-3.8-flash"
OPENROUTER_NEMOTRON = "nvidia/nemotron-3.5-lightning:free"
OPENROUTER_LIQUID = "liquid/lfm-3-1.7b:free"
POLLINATIONS = "openai-fast"
RESERVED = "gemini-2.5-flash"


class _FakeTransports:
    """Patch a router's transports: only ``live`` models answer; the rest
    raise ModelUnavailable. Records every transport attempt in try order.
    The Google fake stands in for the FreeGoogleRouter (which the pool
    reaches through its Google slots); 'google' in ``live`` means the
    Google path answers."""

    def __init__(self, router, live):
        self.router = router
        self.live = set(live)
        self.attempts = []  # (kind, model) in try order
        self._patchers = []

    def __enter__(self):
        def openai_chat(model, prompt, max_tokens):
            self.attempts.append(("openai", model))
            if model in self.live:
                # Mirror the real transport: a successful call records
                # its usage, so the ledger advances and a second call
                # sees the spent budget.
                self.router._model_record(model, 100)
                return '{"ok": true}'
            raise ModelUnavailable(f"{model} down (test)")

        def cloudflare_chat(model, prompt, max_tokens):
            self.attempts.append(("cloudflare", model))
            if model in self.live:
                self.router._model_record(model, 100)
                return '{"ok": true}'
            raise ModelUnavailable(f"{model} down (test)")

        def google_generate(task, prompt, max_tokens, session, api_key):
            self.attempts.append(("google", task))
            if "google" in self.live:
                return '{"ok": true}', GOOGLE_LITE
            raise ModelUnavailable("google down (test)")

        def google_key_generate(cfg, task, prompt, max_tokens):
            # The indexed Google key lanes (G-01…G-07) are always down
            # in the pool tests: they have their own suite
            # (test_google_key_lanes.py) and must never make a real
            # call here. Records the attempt in try order like the rest.
            self.attempts.append(("google-key", cfg["model"]))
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

    def router(self, **kwargs):
        return MultiProviderRouter(None, db_path=self.db_path, **kwargs)

    def seed_openrouter(self, router, requests):
        """Record ``requests`` shared OpenRouter requests in the ledger."""
        for _ in range(requests):
            router._model_record(OPENROUTER_NEMOTRON, 100)


class OrderTests(RouterFixture):
    def test_extract_order_strong_first_plentiful_before_scarce(self):
        router = self.router()
        order = router.order_for("extract")
        self.assertEqual(order, [
            GROQ_120B, GROQ_20B, QWEN,
            NIM_MINIMAX, NIM_GLM,
            CLOUDFLARE,
            GOOGLE_31, GOOGLE_LITE,
            G01_31, G01_LITE, G01_36, G01_H2, G01_38,
            G02_31, G02_LITE, G02_36, G02_H2, G02_38,
            G03_31, G03_LITE, G03_36, G03_H2, G03_38,
            G04_31, G04_LITE, G04_36, G04_H2, G04_38,
            G05_31, G05_LITE, G05_36, G05_H2, G05_38,
            G06_31, G06_LITE, G06_36, G06_H2, G06_38,
            G07_31, G07_LITE, G07_36, G07_H2, G07_38,
            OPENROUTER_NEMOTRON, OPENROUTER_LIQUID,
            POLLINATIONS,
        ])
        # No 2.5-flash anywhere: the grounding reservation holds.
        self.assertNotIn(RESERVED, order)
        # Pollinations is last; OpenRouter (shared 50/day) is after the
        # plentiful lanes (Groq 3,000 RPD, NIM 10,000 RPD, Cloudflare
        # ~39k/day, Google 500/day).
        self.assertEqual(order[-1], POLLINATIONS)
        self.assertLess(order.index(CLOUDFLARE),
                        order.index(OPENROUTER_NEMOTRON))
        self.assertLess(order.index(GOOGLE_LITE),
                        order.index(OPENROUTER_NEMOTRON))
        # The indexed key lanes are overflow after the workspace Google
        # slots, before OpenRouter's scarce shared lane.
        self.assertLess(order.index(GOOGLE_LITE), order.index(G01_31))
        self.assertLess(order.index(G07_38),
                        order.index(OPENROUTER_NEMOTRON))

    def test_match_order_reasoning_first(self):
        router = self.router()
        order = router.order_for("match")
        self.assertEqual(order, [
            GROQ_120B, NIM_MINIMAX, OPENROUTER_NEMOTRON,
            GROQ_20B, QWEN, NIM_GLM, OPENROUTER_LIQUID,
            CLOUDFLARE,
            GOOGLE_31, GOOGLE_LITE,
            G01_31, G01_LITE, G01_36, G01_H2, G01_38,
            G02_31, G02_LITE, G02_36, G02_H2, G02_38,
            G03_31, G03_LITE, G03_36, G03_H2, G03_38,
            G04_31, G04_LITE, G04_36, G04_H2, G04_38,
            G05_31, G05_LITE, G05_36, G05_H2, G05_38,
            G06_31, G06_LITE, G06_36, G06_H2, G06_38,
            G07_31, G07_LITE, G07_36, G07_H2, G07_38,
            POLLINATIONS,
        ])
        self.assertNotIn(RESERVED, order)
        # Judgment work prefers reasoning lanes: OpenRouter's nemotron
        # comes before Cloudflare here (the reverse of the extract order).
        self.assertLess(order.index(OPENROUTER_NEMOTRON),
                        order.index(CLOUDFLARE))
        # The indexed key lanes are overflow after the workspace Google
        # slots here too.
        self.assertLess(order.index(GOOGLE_LITE), order.index(G01_31))
        self.assertLess(order.index(G07_38), order.index(POLLINATIONS))

    def test_extract_and_match_orders_differ(self):
        router = self.router()
        self.assertNotEqual(router.order_for("extract"),
                            router.order_for("match"))

    def test_unknown_task_falls_back_to_default_order(self):
        router = self.router()
        self.assertEqual(router.order_for("nope"), DEFAULT_ORDER)
        self.assertEqual(router.order_for("embed"), DEFAULT_ORDER)

    def test_explicit_constructor_order_wins_for_every_task(self):
        pinned = [CLOUDFLARE, GROQ_120B]
        router = self.router(order=pinned)
        self.assertEqual(router.order_for("extract"), pinned)
        self.assertEqual(router.order_for("match"), pinned)

    def test_task_orders_cover_every_pool_model(self):
        # Every model in the pool appears in each task order exactly once.
        from catalog.model_router import (
            CLOUDFLARE_MODELS, GOOGLE_KEY_MODELS, GROQ_MODELS,
            NVIDIA_NIM_MODELS, OPENROUTER_MODELS, POLLINATIONS_MODELS,
        )
        pool = {m["model"] for m in GROQ_MODELS + NVIDIA_NIM_MODELS
                + OPENROUTER_MODELS + CLOUDFLARE_MODELS + GOOGLE_MODELS
                + GOOGLE_KEY_MODELS + POLLINATIONS_MODELS}
        for task, order in TASK_ORDERS.items():
            self.assertEqual(sorted(order), sorted(pool), task)
            self.assertEqual(len(order), len(set(order)), task)

    def test_reservation_preserved_in_pool_lists(self):
        self.assertNotIn(RESERVED, [m["model"] for m in GOOGLE_MODELS])
        self.assertNotIn(RESERVED, DEFAULT_ORDER)
        for order in TASK_ORDERS.values():
            self.assertNotIn(RESERVED, order)

    def test_grounding_model_unchanged(self):
        # MARKET_GROUNDED_MODEL lives in catalog/gemini.py, which on
        # the live host carries the drift version defining it; a clean
        # checkout has the older file without it. Check it when present,
        # never fail for its absence (same guard as the key-lanes
        # ReservationTests — the G-01/G-02 suite errored on a clean
        # checkout for this import).
        try:
            from catalog.gemini import MARKET_GROUNDED_MODEL
        except ImportError:
            MARKET_GROUNDED_MODEL = None
        if MARKET_GROUNDED_MODEL is not None:
            self.assertEqual(MARKET_GROUNDED_MODEL, RESERVED)


class RoutingTests(RouterFixture):
    def test_extract_served_by_groq_120b_when_all_live(self):
        router = self.router()
        live = {GROQ_120B, GROQ_20B, QWEN, NIM_MINIMAX, NIM_GLM,
                CLOUDFLARE, "google", OPENROUTER_NEMOTRON,
                OPENROUTER_LIQUID, POLLINATIONS}
        with _FakeTransports(router, live) as fake:
            _text, used = router.generate_text("extract", '{"test": true}')
        self.assertEqual(used, GROQ_120B)
        self.assertEqual(fake.attempts, [("openai", GROQ_120B)])

    def test_extract_falls_through_exhausted_lanes_in_order(self):
        router = self.router()
        # Only Cloudflare answers: Groq x3, NIM x2 fail first, in order.
        with _FakeTransports(router, {CLOUDFLARE}) as fake:
            _text, used = router.generate_text("extract", '{"test": true}')
        self.assertEqual(used, CLOUDFLARE)
        self.assertEqual(fake.attempts, [
            ("openai", GROQ_120B), ("openai", GROQ_20B),
            ("openai", QWEN), ("openai", NIM_MINIMAX),
            ("openai", NIM_GLM), ("cloudflare", CLOUDFLARE),
        ])

    def test_extract_reaches_openrouter_only_after_plentiful_lanes(self):
        router = self.router()
        # Only OpenRouter answers: it is attempted after Groq, NIM,
        # Cloudflare, both Google slots and the indexed key lanes —
        # never before them.
        with _FakeTransports(router, {OPENROUTER_NEMOTRON}) as fake:
            _text, used = router.generate_text("extract", '{"test": true}')
        self.assertEqual(used, OPENROUTER_NEMOTRON)
        self.assertEqual(fake.attempts, [
            ("openai", GROQ_120B), ("openai", GROQ_20B),
            ("openai", QWEN), ("openai", NIM_MINIMAX),
            ("openai", NIM_GLM), ("cloudflare", CLOUDFLARE),
            ("google", "extract"), ("google", "extract"),
            ("google-key", G01_31), ("google-key", G01_LITE),
            ("google-key", G01_36), ("google-key", G01_H2),
            ("google-key", G01_38),
            ("google-key", G02_31), ("google-key", G02_LITE),
            ("google-key", G02_36), ("google-key", G02_H2),
            ("google-key", G02_38),
            ("google-key", G03_31), ("google-key", G03_LITE),
            ("google-key", G03_36), ("google-key", G03_H2),
            ("google-key", G03_38),
            ("google-key", G04_31), ("google-key", G04_LITE),
            ("google-key", G04_36), ("google-key", G04_H2),
            ("google-key", G04_38),
            ("google-key", G05_31), ("google-key", G05_LITE),
            ("google-key", G05_36), ("google-key", G05_H2),
            ("google-key", G05_38),
            ("google-key", G06_31), ("google-key", G06_LITE),
            ("google-key", G06_36), ("google-key", G06_H2),
            ("google-key", G06_38),
            ("google-key", G07_31), ("google-key", G07_LITE),
            ("google-key", G07_36), ("google-key", G07_H2),
            ("google-key", G07_38),
            ("openai", OPENROUTER_NEMOTRON),
        ])

    def test_match_tries_reasoning_lanes_before_cloudflare(self):
        router = self.router()
        # Only nemotron and Cloudflare answer: match tries nemotron first.
        with _FakeTransports(router,
                             {OPENROUTER_NEMOTRON, CLOUDFLARE}) as fake:
            _text, used = router.generate_text("match", '{"test": true}')
        self.assertEqual(used, OPENROUTER_NEMOTRON)
        self.assertEqual(fake.attempts, [
            ("openai", GROQ_120B), ("openai", NIM_MINIMAX),
            ("openai", OPENROUTER_NEMOTRON),
        ])

    def test_extract_tries_cloudflare_before_openrouter(self):
        router = self.router()
        # Same live set, extract task: Cloudflare is tried first.
        with _FakeTransports(router,
                             {OPENROUTER_NEMOTRON, CLOUDFLARE}) as fake:
            _text, used = router.generate_text("extract", '{"test": true}')
        self.assertEqual(used, CLOUDFLARE)
        self.assertEqual(fake.attempts, [
            ("openai", GROQ_120B), ("openai", GROQ_20B),
            ("openai", QWEN), ("openai", NIM_MINIMAX),
            ("openai", NIM_GLM), ("cloudflare", CLOUDFLARE),
        ])

    def test_all_exhausted_raises_model_unavailable(self):
        router = self.router()
        with _FakeTransports(router, set()):
            with self.assertRaises(ModelUnavailable):
                router.generate_text("extract", '{"test": true}')

    def test_explicit_order_overrides_task_order(self):
        router = self.router()
        with _FakeTransports(router, {CLOUDFLARE, GROQ_120B}) as fake:
            _text, used = router.generate_text(
                "extract", '{"test": true}', order=[CLOUDFLARE, GROQ_120B])
        self.assertEqual(used, CLOUDFLARE)
        self.assertEqual(fake.attempts, [("cloudflare", CLOUDFLARE)])


class ReserveTests(RouterFixture):
    def _down_except(self, router, live):
        return _FakeTransports(router, live)

    def test_extract_skips_openrouter_at_reserve_line(self):
        # Shared OpenRouter usage 40/50: 10 remain, exactly the reserve.
        # Extract must not spend it; it falls through to Pollinations.
        router = self.router()
        self.seed_openrouter(router, 40)
        live = {OPENROUTER_NEMOTRON, POLLINATIONS}
        with self._down_except(router, live) as fake:
            _text, used = router.generate_text("extract", '{"test": true}')
        self.assertEqual(used, POLLINATIONS)
        self.assertNotIn(("openai", OPENROUTER_NEMOTRON), fake.attempts)
        self.assertNotIn(("openai", OPENROUTER_LIQUID), fake.attempts)
        self.assertIn(("openai", POLLINATIONS), fake.attempts)

    def test_match_spends_openrouter_reserve(self):
        # Same 40/50 ledger: match (a reserved task) may still use it.
        router = self.router()
        self.seed_openrouter(router, 40)
        live = {OPENROUTER_NEMOTRON, POLLINATIONS}
        with self._down_except(router, live) as fake:
            _text, used = router.generate_text("match", '{"test": true}')
        self.assertEqual(used, OPENROUTER_NEMOTRON)
        self.assertIn(("openai", OPENROUTER_NEMOTRON), fake.attempts)

    def test_extract_skips_below_reserve_match_still_spends(self):
        # Shared usage 45/50: 5 remain, below the 10 reserve.
        router = self.router()
        self.seed_openrouter(router, 45)
        live = {OPENROUTER_NEMOTRON, POLLINATIONS}
        with self._down_except(router, live) as fake:
            _text, used = router.generate_text("extract", '{"test": true}')
        self.assertEqual(used, POLLINATIONS)
        self.assertNotIn(("openai", OPENROUTER_NEMOTRON), fake.attempts)
        with self._down_except(router, live) as fake:
            _text, used = router.generate_text("match", '{"test": true}')
        self.assertEqual(used, OPENROUTER_NEMOTRON)

    def test_match_spends_reserve_to_zero_then_skips(self):
        # Shared usage 49/50: match spends the last request, then the
        # lane is exhausted for every task. The second call uses a
        # DIFFERENT prompt on purpose: an identical prompt would now
        # be served from the response cache (2026-12-01) instead of
        # re-testing the exhausted lane.
        router = self.router()
        self.seed_openrouter(router, 49)
        live = {OPENROUTER_NEMOTRON, POLLINATIONS}
        with self._down_except(router, live):
            _text, used = router.generate_text("match", '{"test": true}')
        self.assertEqual(used, OPENROUTER_NEMOTRON)
        with self._down_except(router, live) as fake:
            _text, used = router.generate_text("match", '{"test": 2}')
        self.assertEqual(used, POLLINATIONS)
        self.assertNotIn(("openai", OPENROUTER_NEMOTRON), fake.attempts)

    def test_status_shows_reserve_and_extract_headroom(self):
        router = self.router()
        self.seed_openrouter(router, 40)
        rows = {row["model"]: row for row in router.status()
                if "model" in row}
        nemotron = rows[OPENROUTER_NEMOTRON]
        self.assertEqual(nemotron["rpd_used"], 40)
        self.assertEqual(nemotron["rpd_limit"], 50)
        self.assertEqual(nemotron["reserve_rpd"], 10)
        self.assertEqual(nemotron["reserve_tasks"], ["match"])
        # Extract headroom is zero at the reserve line; match headroom 10.
        self.assertEqual(nemotron["rpd_usable_for_extract"], 0)


class StatusRouteTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.router_db = str(Path(self.temp.name) / 'router.sqlite')
        self.environ = patch.dict(os.environ, {
            'MODEL_ROUTER_ENABLED': '1',
            'MODEL_ROUTER_DB_PATH': self.router_db,
            'REFERENCE_BRIDGE_TOKEN': 'test-bridge-token-0123456789abcdef',
            'REFERENCE_OWNER_IDS': 'owner1',
            'GOOGLE_FREE_ROUTING': '',
        }, clear=False)
        self.environ.start()
        self.addCleanup(self.environ.stop)
        import catalog.gemini as gemini
        gemini._MULTI_ROUTER = None
        gemini._MULTI_ROUTER_TRIED = False
        self.addCleanup(self._reset_router)

    def _reset_router(self):
        import catalog.gemini as gemini
        gemini._MULTI_ROUTER = None
        gemini._MULTI_ROUTER_TRIED = False

    def _client(self):
        import app as app_module
        return app_module.app.test_client()

    def _auth_headers(self):
        return {'X-Molavi-Reference-Token':
                'test-bridge-token-0123456789abcdef',
                'X-Molavi-Actor': 'owner1'}

    def test_model_status_route_returns_orders_and_usage(self):
        response = self._client().get('/pipeline/model-status',
                                      headers=self._auth_headers())
        self.assertEqual(response.status_code, 200)
        data = response.get_json()
        self.assertTrue(data["ok"])
        self.assertEqual(data["task_orders"]["extract"][0], GROQ_120B)
        self.assertEqual(data["task_orders"]["match"][1], NIM_MINIMAX)
        self.assertNotIn(RESERVED, data["task_orders"]["extract"])
        self.assertNotIn(RESERVED, data["task_orders"]["match"])
        self.assertEqual(data["grounding_reserved_model"], RESERVED)
        models = {row["model"]: row for row in data["models"]
                  if "model" in row}
        self.assertEqual(models[OPENROUTER_NEMOTRON]["reserve_rpd"], 10)
        self.assertEqual(models[GROQ_120B]["rpd_limit"], 1000)
        self.assertEqual(models[CLOUDFLARE]["rpd_limit"], 10000)

    def test_model_status_route_requires_owner_auth(self):
        response = self._client().get('/pipeline/model-status')
        self.assertEqual(response.status_code, 401)

    def test_model_status_route_reports_router_disabled(self):
        with patch.dict(os.environ, {'MODEL_ROUTER_ENABLED': ''}):
            self._reset_router()
            response = self._client().get('/pipeline/model-status',
                                          headers=self._auth_headers())
        self.assertEqual(response.status_code, 200)
        data = response.get_json()
        self.assertFalse(data["ok"])
        self.assertEqual(data["error"], "router_disabled")


if __name__ == '__main__':
    unittest.main()
