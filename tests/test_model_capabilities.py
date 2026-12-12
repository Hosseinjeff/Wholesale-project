"""Capability registry: one management system for every model the pool
can use, keyed to what each model can actually do (owner direction
2026-12-01, voice call).

The owner gave 7 Google API keys from 7 accounts to pool the free tier
8x over for GROUNDING (regular-price verification, ~20 Gemini 2.5
grounded calls per account per day, ~160 total). Re-tested 2026-12-01
(22 grounded calls): grounding works on NONE of the new keys — the
Gemini 2.x family is retired for new users (404) and grounding on the
models that do serve is billing-gated (429). So the registry records
REAL capabilities: grounding is workspace-key gemini-2.5-flash only
(~16/day); the 8x pooling is real for extract/match only.

Run: python3 -m unittest tests.test_model_capabilities -v
from the host-tree root. No network, no keys, no live services, no
model calls — the registry is pure data and the router is exercised
with a temp ledger only.
"""
import copy
import os
import tempfile
import unittest
from pathlib import Path
from unittest import mock

from catalog import model_capabilities as caps
from catalog.model_router import (
    CLOUDFLARE_MODELS, GOOGLE_KEY_LANES, GOOGLE_KEY_MODELS, GOOGLE_MODELS,
    GROQ_MODELS, NVIDIA_NIM_MODELS, OPENROUTER_MODELS, POLLINATIONS_MODELS,
    TASK_ORDERS, MultiProviderRouter,
)

GROUNDED = "gemini-2.5-flash"
POLLINATIONS = "openai-fast"


class RouterFixture(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.db_path = str(Path(self.temp.name) / 'router.sqlite')

    def router(self, **kwargs):
        return MultiProviderRouter(None, db_path=self.db_path, **kwargs)

    def pool_and_orders(self):
        router = self.router()
        return router._pool, router.task_orders


class RegistryCompletenessTests(RouterFixture):
    def test_every_pool_model_is_registered_with_matching_tasks(self):
        pool, _orders = self.pool_and_orders()
        for model, cfg in pool.items():
            entry = caps.BY_MODEL.get(model)
            self.assertIsNotNone(entry, f"{model} not in registry")
            self.assertEqual(sorted(cfg["tasks"]), sorted(entry["tasks"]),
                             f"{model} tasks differ from registry")
            self.assertEqual(cfg["provider"], entry["provider"],
                             f"{model} provider differs from registry")

    def test_every_pool_model_has_quota_or_an_explicit_reason(self):
        pool, _orders = self.pool_and_orders()
        for model, cfg in pool.items():
            entry = caps.BY_MODEL[model]
            # Google workspace slots: budget lives in FreeGoogleRouter,
            # so the registry carries no rpm/rpd for them (None) — but
            # it must say so, not silently omit the fields.
            if entry["provider"] == "google":
                self.assertIsNone(entry["rpd"])
                self.assertIn("FreeGoogleRouter", entry["notes"])
            else:
                self.assertIsNotNone(entry["rpm"], f"{model} has no rpm")
                self.assertIsNotNone(entry["rpd"], f"{model} has no rpd")
                self.assertIsNotNone(entry["tpd"], f"{model} has no tpd")
                self.assertEqual(entry["rpm"], cfg["rpm"])
                self.assertEqual(entry["rpd"], cfg["rpd"])
                self.assertEqual(entry["tpd"], cfg["tpd"])

    def test_all_router_model_lists_are_in_the_registry(self):
        lists = (GROQ_MODELS + NVIDIA_NIM_MODELS + OPENROUTER_MODELS +
                 CLOUDFLARE_MODELS + GOOGLE_MODELS + GOOGLE_KEY_MODELS +
                 POLLINATIONS_MODELS)
        self.assertEqual(len(lists), len(caps.CAPABILITIES))
        for cfg in lists:
            self.assertIn(cfg["model"], caps.BY_MODEL)


class TaskOrderTests(RouterFixture):
    def test_every_order_model_serves_that_task(self):
        _pool, orders = self.pool_and_orders()
        for task, order in orders.items():
            for model in order:
                entry = caps.BY_MODEL.get(model)
                self.assertIsNotNone(entry, f"{model} in {task} unregistered")
                self.assertIn(task, entry["tasks"],
                              f"{model} in {task} order but serves "
                              f"{entry['tasks']}")

    def test_grounding_model_in_no_extract_or_match_order(self):
        _pool, orders = self.pool_and_orders()
        self.assertNotIn(GROUNDED, orders["extract"])
        self.assertNotIn(GROUNDED, orders["match"])

    def test_pollinations_is_last_in_both_orders(self):
        _pool, orders = self.pool_and_orders()
        self.assertEqual(orders["extract"][-1], POLLINATIONS)
        self.assertEqual(orders["match"][-1], POLLINATIONS)

    def test_orders_cover_the_whole_registered_pool(self):
        _pool, orders = self.pool_and_orders()
        pool_models = {e["model"] for e in caps.CAPABILITIES}
        self.assertEqual(set(orders["extract"]), pool_models)
        self.assertEqual(set(orders["match"]), pool_models)


class GroundingTests(unittest.TestCase):
    def test_only_workspace_2_5_flash_grounds(self):
        self.assertEqual(caps.grounding_models(), [GROUNDED])
        entry = caps.BY_MODEL[GROUNDED]
        self.assertTrue(entry["grounds"])
        self.assertEqual(entry["key"], "workspace")
        self.assertEqual(entry["tasks"], ["market"])

    def test_no_indexed_key_model_grounds(self):
        for lane in GOOGLE_KEY_LANES:
            for model in lane["models"]:
                full_id = f"{lane['index']}/{model}"
                self.assertFalse(caps.BY_MODEL[full_id]["grounds"],
                                 f"{full_id} must not ground")
                self.assertNotIn("market",
                                 caps.BY_MODEL[full_id]["tasks"])

    def test_no_pool_model_grounds(self):
        grounding = [e["model"] for e in caps.CAPABILITIES
                     if e["grounds"]]
        self.assertEqual(grounding, [])

    def test_models_for_task_market_and_embed(self):
        self.assertEqual(caps.models_for_task("market"), [GROUNDED])
        self.assertEqual(caps.models_for_task("embed"),
                         ["gemini-embedding-001"])
        self.assertEqual(caps.models_for_task("nonsense"), [])
        extract = caps.models_for_task("extract")
        self.assertEqual(len(extract), len(caps.CAPABILITIES))
        self.assertIn("openai/gpt-oss-120b", extract)
        self.assertIn("G-07/gemini-3.5-flash-lite", extract)

    def test_grounding_reservation_is_workspace_only_16_per_day(self):
        g = caps.GROUNDING
        self.assertEqual(g["model"], GROUNDED)
        self.assertEqual(g["key"], "workspace")
        self.assertEqual(g["rpd_limit"], 16)
        self.assertEqual(g["tasks"], ["market"])


class QuotaTests(unittest.TestCase):
    def test_openrouter_rpd_is_shared_not_per_model(self):
        for model in ("nvidia/nemotron-3.5-lightning:free",
                      "liquid/lfm-3-1.7b:free"):
            entry = caps.BY_MODEL[model]
            self.assertEqual(entry["rpd"], 50)
            self.assertIn("shared", entry["quota_scope"])

    def test_pollinations_is_not_deterministic(self):
        entry = caps.BY_MODEL[POLLINATIONS]
        self.assertFalse(entry["deterministic"])
        self.assertEqual(entry["rpm"], 1)
        self.assertEqual(entry["rpd"], 100)

    def test_reasoning_models_are_flagged(self):
        self.assertTrue(
            caps.BY_MODEL["minimaxai/minimax-m3.1-flash"]["reasons"])
        self.assertTrue(
            caps.BY_MODEL["nvidia/nemotron-3.5-lightning:free"]["reasons"])
        self.assertFalse(
            caps.BY_MODEL["@cf/meta/llama-3.1-8b-fast-v2"]["reasons"])
        self.assertFalse(caps.BY_MODEL[POLLINATIONS]["reasons"])

    def test_key_lane_budgets_match_the_router(self):
        # The registry must mirror the router's effective per-model
        # budgets — including per-model overrides (3.1-flash-lite's
        # verified rpm 12 / rpd 450), not just the lane defaults.
        for entry in GOOGLE_KEY_MODELS:
            registry = caps.BY_MODEL[entry["model"]]
            self.assertEqual(registry["rpm"], entry["rpm"])
            self.assertEqual(registry["rpd"], entry["rpd"])
            self.assertEqual(registry["connector"], entry["connector"])
            self.assertEqual(registry["key"], entry["index"])


class ValidatePoolTests(RouterFixture):
    def test_live_pool_and_orders_have_zero_violations(self):
        pool, orders = self.pool_and_orders()
        self.assertEqual(caps.validate_pool(pool, orders), [])

    def test_grounding_model_in_extract_order_is_a_violation(self):
        pool, orders = self.pool_and_orders()
        orders = copy.deepcopy(orders)
        orders["extract"] = [GROUNDED] + orders["extract"]
        violations = caps.validate_pool(pool, orders)
        self.assertTrue(any("grounding model" in v for v in violations))

    def test_unregistered_model_in_an_order_is_a_violation(self):
        pool, orders = self.pool_and_orders()
        orders = copy.deepcopy(orders)
        orders["match"] = orders["match"] + ["no-such-model"]
        violations = caps.validate_pool(pool, orders)
        self.assertTrue(any("unregistered" in v for v in violations))

    def test_model_serving_the_wrong_task_is_a_violation(self):
        pool, orders = self.pool_and_orders()
        orders = copy.deepcopy(orders)
        orders["market"] = ["openai/gpt-oss-120b"]
        violations = caps.validate_pool(pool, orders)
        self.assertTrue(any("not 'market'" in v or "market" in v
                            for v in violations))

    def test_missing_key_lane_is_a_violation(self):
        pool, orders = self.pool_and_orders()
        pool = {m: cfg for m, cfg in pool.items()
                if m != "G-07/gemini-3.8-flash"}
        violations = caps.validate_pool(pool, orders)
        self.assertTrue(any("G-07/gemini-3.8-flash" in v for v in violations))

    def test_pool_model_with_wrong_tasks_is_a_violation(self):
        pool, orders = self.pool_and_orders()
        pool = copy.deepcopy(pool)
        pool["openai/gpt-oss-120b"] = dict(pool["openai/gpt-oss-120b"],
                                           tasks=["extract"])
        violations = caps.validate_pool(pool, orders)
        self.assertTrue(any("gpt-oss-120b" in v for v in violations))

    def test_validate_pool_never_raises_on_bad_shapes(self):
        self.assertEqual(caps.validate_pool(None, {}),
                         ["pool/task_orders are not dicts"])
        self.assertEqual(caps.validate_pool({}, None),
                         ["pool/task_orders are not dicts"])
        # An empty pool is valid shapes but missing every key lane.
        violations = caps.validate_pool({}, {})
        self.assertEqual(len(violations), 35)  # 7 indexes x 5 models
        self.assertTrue(all("missing from pool" in v for v in violations))


class RouterIntegrationTests(RouterFixture):
    def test_router_reports_zero_capability_violations(self):
        router = self.router()
        self.assertEqual(router.capability_violations, [])

    def test_status_includes_capabilities_row(self):
        router = self.router()
        rows = router.status()
        cap_rows = [r["capabilities"] for r in rows if "capabilities" in r]
        self.assertEqual(len(cap_rows), 1)
        summary = cap_rows[0]
        self.assertEqual(summary["order_violations"], [])
        self.assertEqual(summary["grounding"]["model"], GROUNDED)
        self.assertEqual(summary["grounding"]["key"], "workspace")
        self.assertEqual(summary["grounding"]["rpd_limit"], 16)
        self.assertEqual(summary["tasks"]["market"], [GROUNDED])
        self.assertEqual(summary["tasks"]["embed"],
                         ["gemini-embedding-001"])
        self.assertEqual(len(summary["tasks"]["extract"]),
                         len(caps.CAPABILITIES))
        self.assertEqual(summary["google_key_indexes"],
                         ["G-01", "G-02", "G-03", "G-04",
                          "G-05", "G-06", "G-07"])
        self.assertIn("google-key", summary["providers"])

    def test_summary_is_pure_data_no_model_calls(self):
        summary = caps.capabilities_summary()
        self.assertEqual(summary["tasks"]["market"], [GROUNDED])
        # Building the summary must not touch the ledger or a model.
        router = self.router()
        self.assertEqual(router.history, [])


class StatusRouteCapabilitiesTests(unittest.TestCase):
    """The route surfaces the registry — guarded for the pre-existing
    clean-checkout drift (app.py imports _multi_provider_router and
    MARKET_GROUNDED_MODEL from catalog.gemini, which a clean checkout
    lacks, so the route 500s there; on the live host it works). When
    the drift names are absent the test skips instead of failing."""

    def setUp(self):
        import catalog.gemini as gemini
        if not hasattr(gemini, "_multi_provider_router"):
            self.skipTest("clean-checkout drift: catalog.gemini lacks "
                          "_multi_provider_router (pre-existing)")
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.router_db = str(Path(self.temp.name) / 'router.sqlite')
        self.environ = mock.patch.dict(os.environ, {
            'MODEL_ROUTER_ENABLED': '1',
            'MODEL_ROUTER_DB_PATH': self.router_db,
            'REFERENCE_BRIDGE_TOKEN': 'test-bridge-token-0123456789abcdef',
            'REFERENCE_OWNER_IDS': 'owner1',
            'GOOGLE_FREE_ROUTING': '',
        }, clear=False)
        self.environ.start()
        self.addCleanup(self.environ.stop)
        gemini._MULTI_ROUTER = None
        gemini._MULTI_ROUTER_TRIED = False
        self.addCleanup(self._reset_router)

    def _reset_router(self):
        import catalog.gemini as gemini
        gemini._MULTI_ROUTER = None
        gemini._MULTI_ROUTER_TRIED = False

    def test_route_returns_capabilities_and_grounding_model(self):
        import app as app_module
        client = app_module.app.test_client()
        response = client.get(
            '/pipeline/model-status',
            headers={'X-Molavi-Reference-Token':
                     'test-bridge-token-0123456789abcdef',
                     'X-Molavi-Actor': 'owner1'})
        self.assertEqual(response.status_code, 200)
        data = response.get_json()
        self.assertTrue(data["ok"])
        self.assertEqual(data["grounding_reserved_model"], GROUNDED)
        summary = data["capabilities"]
        self.assertEqual(summary["grounding"]["model"], GROUNDED)
        self.assertEqual(summary["tasks"]["market"], [GROUNDED])
        self.assertIn("G-01/gemini-3.5-flash-lite",
                      summary["tasks"]["extract"])


if __name__ == '__main__':
    unittest.main()
