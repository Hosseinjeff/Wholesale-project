"""Indexed Google keys G-01 (H2), G-02 (FZ), G-03 (SET), G-04 (GHF),
G-05 (DKH), G-06 (PCH) and G-07 (AJF): extra Google lanes for
extract/match only (owner key-indexing plan, 2026-12-01).

Verified live 2026-12-01 (do not re-verify by burning budget):
  - plain gemini-3.5-flash-lite returns 200 on all seven keys.
  - gemini-2.5-flash returns 404 "no longer available to new users" —
    new accounts do not get it. Never route it to any key lane.
  - grounding returns 429 billing on all seven keys (3.5-flash-lite and
    4-hydrogen). Never route grounding to any key lane; grounding stays
    on the workspace key's 2.5-flash only.
  - gemini-3.8-flash returns 503 high demand (transient) — usable when
    it serves.

Run: python3 -m unittest tests.test_google_key_lanes -v
from the host-tree root. No network, no keys, no live services: the
connector surrogate and the HTTP layer are both stubbed.
"""
import json
import tempfile
import unittest
import urllib.error
import urllib.parse
from pathlib import Path
from unittest.mock import patch

from catalog.model_router import (
    DEFAULT_ORDER, GOOGLE_KEY_LANES, GOOGLE_KEY_MODELS, TASK_ORDERS,
    ModelUnavailable, MultiProviderRouter,
)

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
RESERVED = "gemini-2.5-flash"

GOOD_BODY = {
    "candidates": [{"finishReason": "STOP",
                    "content": {"parts": [{"text": '{"ok": true}'}]}}],
    "usageMetadata": {"totalTokenCount": 42},
}


class _FakeResponse:
    """Minimal HTTP response: chunked reads, context manager."""

    def __init__(self, payload):
        self._payload = payload
        self._sent = False

    def read(self, _n=-1):
        if self._sent:
            return b""
        self._sent = True
        return self._payload

    def __enter__(self):
        return self

    def __exit__(self, *exc):
        return False


class _FakeOtherTransports:
    """Patch the non-key transports down: only the key lanes can answer."""

    def __init__(self, router):
        self.router = router
        self._patchers = []

    def __enter__(self):
        def _down(*_args, **_kwargs):
            raise ModelUnavailable("down (test)")

        self._patchers = [
            patch.object(self.router, "_openai_chat", _down),
            patch.object(self.router, "_cloudflare_chat", _down),
            patch.object(self.router, "_google_generate", _down),
        ]
        for patcher in self._patchers:
            patcher.start()
        return self

    def __exit__(self, *exc):
        for patcher in self._patchers:
            patcher.stop()
        return False


class _FakeKeyHTTP:
    """Stub the connector surrogate + the HTTP layer for the key lanes.

    ``behaviour`` maps a connector name to an HTTP status int to raise
    as HTTPError (200 answers with GOOD_BODY). Records every surrogate
    call and every request, so the test can prove the real path
    (surrogate in the query, correct host, correct body, ledger record)
    without a key or a network.
    """

    def __init__(self, behaviour):
        self.behaviour = behaviour
        self.surrogate_calls = []  # (url, connector, allowed_hosts)
        self.requests = []         # urllib Request objects
        self._patchers = []

    def __enter__(self):
        def fake_surrogate(url, credential_name, *, entry_name="access_token",
                           allowed_hosts=()):
            self.surrogate_calls.append(
                (url, credential_name, tuple(allowed_hosts)))
            parsed = urllib.parse.urlsplit(url)
            query = urllib.parse.parse_qsl(parsed.query,
                                           keep_blank_values=True)
            query.append(("key", "FAKE-SURROGATE-" + credential_name))
            return urllib.parse.urlunsplit(parsed._replace(
                query=urllib.parse.urlencode(query)))

        def fake_build_opener(*_handlers):
            outer = self

            class _Opener:
                def open(self, request, timeout=None):
                    outer.requests.append(request)
                    parsed = urllib.parse.urlsplit(request.full_url)
                    query = dict(urllib.parse.parse_qsl(parsed.query))
                    surrogate = query.get("key", "")
                    connector = surrogate.replace("FAKE-SURROGATE-", "")
                    status = outer.behaviour.get(connector, 200)
                    if status != 200:
                        raise urllib.error.HTTPError(
                            request.full_url, status, "test", None, None)
                    return _FakeResponse(json.dumps(GOOD_BODY).encode())

            return _Opener()

        self._patchers = [
            patch("catalog.model_router.url_with_surrogate_query_param",
                  fake_surrogate),
            patch("urllib.request.build_opener", fake_build_opener),
        ]
        for patcher in self._patchers:
            patcher.start()
        return self

    def __exit__(self, *exc):
        for patcher in self._patchers:
            patcher.stop()
        return False


class _FakeKeyTransports:
    """Patch all transports: only the key indexes in ``live`` answer."""

    def __init__(self, router, live_indexes):
        self.router = router
        self.live = set(live_indexes)
        self.attempts = []  # (kind, model) in try order
        self._patchers = []

    def __enter__(self):
        def openai_chat(model, prompt, max_tokens):
            self.attempts.append(("openai", model))
            raise ModelUnavailable(f"{model} down (test)")

        def cloudflare_chat(model, prompt, max_tokens):
            self.attempts.append(("cloudflare", model))
            raise ModelUnavailable(f"{model} down (test)")

        def google_generate(task, prompt, max_tokens, session, api_key):
            self.attempts.append(("google", task))
            raise ModelUnavailable("google down (test)")

        def google_key_generate(cfg, task, prompt, max_tokens):
            self.attempts.append(("google-key", cfg["model"]))
            if cfg["index"] in self.live:
                self.router._model_record(cfg["model"], 100)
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

    def router(self, **kwargs):
        return MultiProviderRouter(None, db_path=self.db_path, **kwargs)


class ConfigTests(RouterFixture):
    def test_seven_lanes_g01_to_g07_with_their_connectors(self):
        self.assertEqual([lane["index"] for lane in GOOGLE_KEY_LANES],
                         ["G-01", "G-02", "G-03", "G-04", "G-05", "G-06",
                          "G-07"])
        self.assertEqual([lane["connector"] for lane in GOOGLE_KEY_LANES],
                         ["custom.google-g1", "custom.google-g2",
                          "custom.google-g3", "custom.google-g4",
                          "custom.google-g5", "custom.google-g6",
                          "custom.google-g7"])
        for lane in GOOGLE_KEY_LANES:
            self.assertEqual(lane["tasks"], ["extract", "match"])
            self.assertEqual(lane["models"],
                             ["gemini-3.1-flash-lite", "gemini-3.5-flash-lite",
                              "gemini-3.6-flash", "gemini-4-hydrogen",
                              "gemini-3.8-flash"])

    def test_pool_entries_carry_the_index(self):
        self.assertEqual([m["model"] for m in GOOGLE_KEY_MODELS],
                         [G01_31, G01_LITE, G01_36, G01_H2, G01_38,
                          G02_31, G02_LITE, G02_36, G02_H2, G02_38,
                          G03_31, G03_LITE, G03_36, G03_H2, G03_38,
                          G04_31, G04_LITE, G04_36, G04_H2, G04_38,
                          G05_31, G05_LITE, G05_36, G05_H2, G05_38,
                          G06_31, G06_LITE, G06_36, G06_H2, G06_38,
                          G07_31, G07_LITE, G07_36, G07_H2, G07_38])
        for entry in GOOGLE_KEY_MODELS:
            self.assertEqual(entry["provider"], "google-key")
            self.assertEqual(entry["tasks"], ["extract", "match"])
            self.assertNotEqual(entry["key_model"], RESERVED)

    def test_no_2_5_flash_anywhere_in_the_key_lanes(self):
        self.assertNotIn(RESERVED, [m["model"] for m in GOOGLE_KEY_MODELS])
        for order in TASK_ORDERS.values():
            self.assertNotIn(RESERVED, order)
        self.assertNotIn(RESERVED, DEFAULT_ORDER)

    def test_key_lanes_sit_after_workspace_google_in_both_orders(self):
        for task in ("extract", "match"):
            order = TASK_ORDERS[task]
            self.assertLess(order.index("gemini-3.1-flash-lite"),
                            order.index(G01_31))
            self.assertLess(order.index(G01_31), order.index(G01_LITE))
            self.assertLess(order.index(G01_LITE), order.index(G01_36))
            self.assertLess(order.index(G01_36), order.index(G01_H2))
            self.assertLess(order.index(G01_H2), order.index(G01_38))
            self.assertLess(order.index(G01_38), order.index(G02_31))
            self.assertLess(order.index(G02_31), order.index(G02_LITE))
            self.assertLess(order.index(G02_LITE), order.index(G02_36))
            self.assertLess(order.index(G02_36), order.index(G02_H2))
            self.assertLess(order.index(G02_H2), order.index(G02_38))
            self.assertLess(order.index(G02_38), order.index(G03_31))
            self.assertLess(order.index(G03_31), order.index(G03_LITE))
            self.assertLess(order.index(G03_LITE), order.index(G03_36))
            self.assertLess(order.index(G03_36), order.index(G03_H2))
            self.assertLess(order.index(G03_H2), order.index(G03_38))
            self.assertLess(order.index(G03_38), order.index(G04_31))
            self.assertLess(order.index(G04_31), order.index(G04_LITE))
            self.assertLess(order.index(G04_LITE), order.index(G04_36))
            self.assertLess(order.index(G04_36), order.index(G04_H2))
            self.assertLess(order.index(G04_H2), order.index(G04_38))
            self.assertLess(order.index(G04_38), order.index(G05_31))
            self.assertLess(order.index(G05_31), order.index(G05_LITE))
            self.assertLess(order.index(G05_LITE), order.index(G05_36))
            self.assertLess(order.index(G05_36), order.index(G05_H2))
            self.assertLess(order.index(G05_H2), order.index(G05_38))
            self.assertLess(order.index(G05_38), order.index(G06_31))
            self.assertLess(order.index(G06_31), order.index(G06_LITE))
            self.assertLess(order.index(G06_LITE), order.index(G06_36))
            self.assertLess(order.index(G06_36), order.index(G06_H2))
            self.assertLess(order.index(G06_H2), order.index(G06_38))
            self.assertLess(order.index(G06_38), order.index(G07_31))
            self.assertLess(order.index(G07_31), order.index(G07_LITE))
            self.assertLess(order.index(G07_LITE), order.index(G07_36))
            self.assertLess(order.index(G07_36), order.index(G07_H2))
            self.assertLess(order.index(G07_H2), order.index(G07_38))


class RoutingTests(RouterFixture):
    def test_g01_serves_extract_and_is_logged_as_g01(self):
        router = self.router()
        with _FakeKeyTransports(router, {"G-01"}) as fake:
            _text, used = router.generate_text("extract", '{"test": true}')
        self.assertEqual(used, G01_31)
        # The history logs the failed lanes first, then the success.
        self.assertEqual(router.history[-1], ("extract", G01_31, True))
        self.assertIn(("extract", G01_31, True), router.history)
        self.assertTrue(all(not ok for _t, _m, ok in router.history[:-1]))
        key_attempts = [a[1] for a in fake.attempts if a[0] == "google-key"]
        self.assertEqual(key_attempts, [G01_31])

    def test_g02_serves_extract_when_g01_is_down(self):
        router = self.router()
        with _FakeKeyTransports(router, {"G-02"}) as fake:
            _text, used = router.generate_text("extract", '{"test": true}')
        self.assertEqual(used, G02_31)
        key_attempts = [a[1] for a in fake.attempts if a[0] == "google-key"]
        self.assertEqual(key_attempts,
                         [G01_31, G01_LITE, G01_36, G01_H2, G01_38,
                          G02_31])

    def test_g01_serves_match(self):
        router = self.router()
        with _FakeKeyTransports(router, {"G-01"}):
            _text, used = router.generate_text("match", '{"test": true}')
        self.assertEqual(used, G01_31)
        self.assertEqual(router.history[-1], ("match", G01_31, True))
        self.assertIn(("match", G01_31, True), router.history)

    def test_g03_serves_extract_when_g01_g02_are_down(self):
        router = self.router()
        with _FakeKeyTransports(router, {"G-03"}) as fake:
            _text, used = router.generate_text("extract", '{"test": true}')
        self.assertEqual(used, G03_31)
        key_attempts = [a[1] for a in fake.attempts if a[0] == "google-key"]
        self.assertEqual(key_attempts,
                         [G01_31, G01_LITE, G01_36, G01_H2, G01_38,
                          G02_31, G02_LITE, G02_36, G02_H2, G02_38,
                          G03_31])

    def test_g07_serves_extract_when_g01_to_g06_are_down(self):
        router = self.router()
        with _FakeKeyTransports(router, {"G-07"}) as fake:
            _text, used = router.generate_text("extract", '{"test": true}')
        self.assertEqual(used, G07_31)
        key_attempts = [a[1] for a in fake.attempts if a[0] == "google-key"]
        self.assertEqual(key_attempts,
                         [G01_31, G01_LITE, G01_36, G01_H2, G01_38,
                          G02_31, G02_LITE, G02_36, G02_H2, G02_38,
                          G03_31, G03_LITE, G03_36, G03_H2, G03_38,
                          G04_31, G04_LITE, G04_36, G04_H2, G04_38,
                          G05_31, G05_LITE, G05_36, G05_H2, G05_38,
                          G06_31, G06_LITE, G06_36, G06_H2, G06_38,
                          G07_31])

    def test_g05_serves_match(self):
        router = self.router()
        with _FakeKeyTransports(router, {"G-05"}):
            _text, used = router.generate_text("match", '{"test": true}')
        self.assertEqual(used, G05_31)
        self.assertEqual(router.history[-1], ("match", G05_31, True))
        self.assertIn(("match", G05_31, True), router.history)

    def test_grounding_never_reaches_a_key_lane(self):
        router = self.router()
        with _FakeKeyTransports(router,
                                {"G-01", "G-02", "G-03", "G-04", "G-05",
                                 "G-06", "G-07"}) as fake:
            with self.assertRaises(ModelUnavailable):
                router.generate_text("market", '{"test": true}')
        self.assertEqual(
            [a for a in fake.attempts if a[0] == "google-key"], [])

    def test_key_transport_refuses_market_and_2_5_flash_directly(self):
        router = self.router()
        cfg = next(m for m in GOOGLE_KEY_MODELS if m["model"] == G01_LITE)
        with self.assertRaises(ModelUnavailable):
            router._google_key_generate(cfg, "market", "x", 100)
        bad = dict(cfg, key_model=RESERVED)
        with self.assertRaises(ModelUnavailable):
            router._google_key_generate(bad, "extract", "x", 100)


class UsageAwareOrderingTests(RouterFixture):
    """Least-used key lane first: load spreads across keys instead of
    hammering G-01 until its cap, then G-02, and so on."""

    def test_least_used_lane_goes_first(self):
        router = self.router()
        for _ in range(5):
            router._model_record(G01_LITE, 100)
        live = {"G-01", "G-02", "G-03", "G-04", "G-05", "G-06", "G-07"}
        with _FakeKeyTransports(router, live) as fake:
            _text, used = router.generate_text("extract", '{"test": true}')
        self.assertEqual(used, G02_31)
        key_attempts = [a[1] for a in fake.attempts if a[0] == "google-key"]
        self.assertEqual(key_attempts, [G02_31])

    def test_ties_keep_the_static_order(self):
        router = self.router()
        live = {"G-01", "G-02", "G-03", "G-04", "G-05", "G-06", "G-07"}
        with _FakeKeyTransports(router, live) as fake:
            _text, used = router.generate_text("extract", '{"test": true}')
        self.assertEqual(used, G01_31)
        key_attempts = [a[1] for a in fake.attempts if a[0] == "google-key"]
        self.assertEqual(key_attempts, [G01_31])

    def test_tail_lane_goes_first_when_it_is_the_least_used(self):
        router = self.router()
        for model in (G01_LITE, G02_LITE, G03_LITE, G04_LITE, G05_LITE,
                      G06_LITE):
            router._model_record(model, 100)
        live = {"G-01", "G-02", "G-03", "G-04", "G-05", "G-06", "G-07"}
        with _FakeKeyTransports(router, live) as fake:
            _text, used = router.generate_text("extract", '{"test": true}')
        self.assertEqual(used, G07_31)
        key_attempts = [a[1] for a in fake.attempts if a[0] == "google-key"]
        self.assertEqual(key_attempts, [G07_31])

    def test_usage_aware_order_applies_to_match_too(self):
        router = self.router()
        router._model_record(G01_LITE, 100)
        router._model_record(G01_LITE, 100)
        live = {"G-01", "G-02", "G-03", "G-04", "G-05", "G-06", "G-07"}
        with _FakeKeyTransports(router, live):
            _text, used = router.generate_text("match", '{"test": true}')
        self.assertEqual(used, G02_31)

    def test_explicit_order_pin_is_not_reordered(self):
        router = self.router()
        for _ in range(5):
            router._model_record(G01_LITE, 100)
        with _FakeKeyTransports(router, {"G-01"}) as fake:
            _text, used = router.generate_text(
                "extract", '{"test": true}', order=[G01_LITE, G02_LITE])
        self.assertEqual(used, G01_LITE)
        key_attempts = [a[1] for a in fake.attempts if a[0] == "google-key"]
        self.assertEqual(key_attempts, [G01_LITE])

    def test_usage_aware_order_helper_sorts_lanes_by_calls(self):
        router = self.router()
        for _ in range(5):
            router._model_record(G01_LITE, 100)
        for _ in range(3):
            router._model_record(G02_LITE, 100)
        router._model_record(G03_LITE, 100)
        order = router._usage_aware_order(router.order_for("extract"))
        key_entries = [m for m in order
                       if m.startswith("G-0")]
        self.assertEqual(key_entries,
                         [G04_31, G04_LITE, G04_36, G04_H2, G04_38,
                          G05_31, G05_LITE, G05_36, G05_H2, G05_38,
                          G06_31, G06_LITE, G06_36, G06_H2, G06_38,
                          G07_31, G07_LITE, G07_36, G07_H2, G07_38,
                          G03_31, G03_LITE, G03_36, G03_H2, G03_38,
                          G02_31, G02_LITE, G02_36, G02_H2, G02_38,
                          G01_31, G01_LITE, G01_36, G01_H2, G01_38])
        # Everything else stays exactly where the static order puts it.
        static = router.order_for("extract")
        self.assertEqual([m for m in order if not m.startswith("G-0")],
                         [m for m in static if not m.startswith("G-0")])


class TransportTests(RouterFixture):
    def test_real_path_surrogate_in_query_correct_host_body_and_ledger(self):
        router = self.router()
        behaviour = {"custom.google-g1": 200}
        with _FakeOtherTransports(router), \
                _FakeKeyHTTP(behaviour) as fake:
            _text, used = router.generate_text(
                "extract", '{"test": true}', order=[G01_LITE])
        self.assertEqual(used, G01_LITE)
        # One surrogate call, for the G-01 connector, on the right host.
        self.assertEqual(len(fake.surrogate_calls), 1)
        url, connector, hosts = fake.surrogate_calls[0]
        self.assertEqual(connector, "custom.google-g1")
        self.assertEqual(tuple(hosts), ("generativelanguage.googleapis.com",))
        parsed = urllib.parse.urlsplit(url)
        self.assertEqual(parsed.netloc, "generativelanguage.googleapis.com")
        self.assertIn("gemini-3.5-flash-lite", parsed.path)
        # The surrogate rides in the query string of the actual request
        # URL (the surrogate's input URL carries no key yet).
        request_url = urllib.parse.urlsplit(fake.requests[0].full_url)
        query = dict(urllib.parse.parse_qsl(request_url.query))
        self.assertTrue(query.get("key", "").startswith("FAKE-SURROGATE-"))
        # One POST, JSON body, no Authorization header.
        self.assertEqual(len(fake.requests), 1)
        request = fake.requests[0]
        self.assertEqual(request.get_method(), "POST")
        self.assertEqual(request.get_header("User-agent"),
                         "Mozilla/5.0 Muse/1.0")
        self.assertIsNone(request.get_header("Authorization"))
        body = json.loads(request.data.decode("utf-8"))
        self.assertEqual(body["contents"],
                         [{"parts": [{"text": '{"test": true}'}]}])
        self.assertEqual(body["generationConfig"]["temperature"], 0)
        self.assertEqual(body["generationConfig"]["candidateCount"], 1)
        # The ledger records the call under the indexed model id.
        status = router.status()
        row = next(r for r in status if r.get("model") == G01_LITE)
        self.assertEqual(row["rpd_used"], 1)
        self.assertEqual(row["tokens_used"], 42)
        self.assertEqual(row["key_index"], "G-01")
        self.assertFalse(row["key_revoked"])

    def test_tail_lane_g07_real_path_surrogate_and_ledger(self):
        # Same proof for the last lane: the surrogate goes to the G-07
        # connector and the ledger records the call under G-07.
        router = self.router()
        behaviour = {"custom.google-g7": 200}
        with _FakeOtherTransports(router), \
                _FakeKeyHTTP(behaviour) as fake:
            _text, used = router.generate_text(
                "extract", '{"test": true}', order=[G07_LITE])
        self.assertEqual(used, G07_LITE)
        self.assertEqual(len(fake.surrogate_calls), 1)
        url, connector, hosts = fake.surrogate_calls[0]
        self.assertEqual(connector, "custom.google-g7")
        self.assertEqual(tuple(hosts), ("generativelanguage.googleapis.com",))
        parsed = urllib.parse.urlsplit(url)
        self.assertEqual(parsed.netloc, "generativelanguage.googleapis.com")
        self.assertIn("gemini-3.5-flash-lite", parsed.path)
        self.assertEqual(len(fake.requests), 1)
        self.assertEqual(fake.requests[0].get_method(), "POST")
        self.assertIsNone(fake.requests[0].get_header("Authorization"))
        status = router.status()
        row = next(r for r in status if r.get("model") == G07_LITE)
        self.assertEqual(row["rpd_used"], 1)
        self.assertEqual(row["tokens_used"], 42)
        self.assertEqual(row["key_index"], "G-07")
        self.assertFalse(row["key_revoked"])

    def test_reasoning_key_models_floor_small_token_budgets_at_256(self):
        # 3.6-flash and 4-hydrogen spend ~60 thinking tokens before
        # answering (verified live 2026-12-05: 4-hydrogen returned EMPTY
        # text at max_tokens=64), so the transport floors their
        # maxOutputTokens at 256; a non-reasoning lane (3.5-flash-lite)
        # keeps the caller's small budget.
        router = self.router()
        behaviour = {"custom.google-g2": 200}
        with _FakeOtherTransports(router), \
                _FakeKeyHTTP(behaviour) as fake:
            _text, used = router.generate_text(
                "extract", '{"test": true}', order=[G02_36], max_tokens=64)
        self.assertEqual(used, G02_36)
        body = json.loads(fake.requests[0].data.decode("utf-8"))
        self.assertEqual(body["generationConfig"]["maxOutputTokens"], 256)
        # A different prompt on purpose: an identical one would be
        # served from the response cache instead of hitting the lane.
        behaviour = {"custom.google-g1": 200}
        with _FakeOtherTransports(router), \
                _FakeKeyHTTP(behaviour) as fake:
            _text, used = router.generate_text(
                "extract", '{"test": 2}', order=[G01_LITE], max_tokens=64)
        self.assertEqual(used, G01_LITE)
        body = json.loads(fake.requests[0].data.decode("utf-8"))
        self.assertEqual(body["generationConfig"]["maxOutputTokens"], 64)


class RevocationTests(RouterFixture):
    def test_401_on_g01_revokes_the_index_and_falls_back_to_g02(self):
        router = self.router()
        behaviour = {"custom.google-g1": 401, "custom.google-g2": 200}
        with _FakeOtherTransports(router), _FakeKeyHTTP(behaviour) as fake:
            _text, used = router.generate_text("extract", '{"test": true}')
        self.assertEqual(used, G02_31)
        self.assertTrue(router._key_index_revoked("G-01"))
        self.assertFalse(router._key_index_revoked("G-02"))
        self.assertEqual([c for _u, c, _h in fake.surrogate_calls],
                         ["custom.google-g1", "custom.google-g2"])
        # The 401 is recorded persistently: a second call skips G-01
        # entirely (no surrogate call, no HTTP attempt for it). It goes
        # to the least-used lane instead (G-03: G-02 served the first
        # call, so usage-aware ordering prefers an unused lane). The
        # second call uses a DIFFERENT prompt on purpose: an identical
        # prompt would now be served from the response cache (2026-12-01)
        # instead of re-testing the revoked lane.
        with _FakeOtherTransports(router), \
                _FakeKeyHTTP(behaviour) as fake2:
            _text, used = router.generate_text("extract", '{"test": 2}')
        self.assertEqual(used, G03_31)
        self.assertEqual([c for _u, c, _h in fake2.surrogate_calls],
                         ["custom.google-g3"])

    def test_401_on_g03_revokes_the_index_and_falls_back_to_g04(self):
        router = self.router()
        # G-01/G-02 are 429-blocked (not revoked); G-03 401s and is
        # revoked; G-04 answers.
        behaviour = {"custom.google-g1": 429, "custom.google-g2": 429,
                     "custom.google-g3": 401, "custom.google-g4": 200}
        with _FakeOtherTransports(router), _FakeKeyHTTP(behaviour) as fake:
            _text, used = router.generate_text("extract", '{"test": true}')
        self.assertEqual(used, G04_31)
        self.assertTrue(router._key_index_revoked("G-03"))
        self.assertFalse(router._key_index_revoked("G-01"))
        self.assertFalse(router._key_index_revoked("G-02"))
        self.assertFalse(router._key_index_revoked("G-04"))
        # Each 429 lane is tried on all five of its models before the
        # router moves on; the 401 lane revokes on its first model.
        self.assertEqual([c for _u, c, _h in fake.surrogate_calls],
                         ["custom.google-g1"] * 5 + ["custom.google-g2"] * 5 +
                         ["custom.google-g3", "custom.google-g4"])

    def test_401_on_g06_revokes_the_index_and_falls_back_to_g07(self):
        router = self.router()
        behaviour = {"custom.google-g1": 429, "custom.google-g2": 429,
                     "custom.google-g3": 429, "custom.google-g4": 429,
                     "custom.google-g5": 429, "custom.google-g6": 401,
                     "custom.google-g7": 200}
        with _FakeOtherTransports(router), _FakeKeyHTTP(behaviour):
            _text, used = router.generate_text("extract", '{"test": true}')
        self.assertEqual(used, G07_31)
        self.assertTrue(router._key_index_revoked("G-06"))
        self.assertFalse(router._key_index_revoked("G-07"))

    def test_403_revokes_too(self):
        router = self.router()
        behaviour = {"custom.google-g1": 403, "custom.google-g2": 403,
                     "custom.google-g3": 403, "custom.google-g4": 403,
                     "custom.google-g5": 403, "custom.google-g6": 403,
                     "custom.google-g7": 403}
        with _FakeOtherTransports(router), _FakeKeyHTTP(behaviour):
            with self.assertRaises(ModelUnavailable):
                router.generate_text("extract", '{"test": true}')
        for index in ("G-01", "G-02", "G-03", "G-04", "G-05", "G-06",
                      "G-07"):
            self.assertTrue(router._key_index_revoked(index))

    def test_404_on_3_8_flash_blocks_15_minutes_without_revoking(self):
        router = self.router(order=[G01_38])
        behaviour = {"custom.google-g1": 404}
        with _FakeOtherTransports(router), _FakeKeyHTTP(behaviour):
            with self.assertRaises(ModelUnavailable):
                router.generate_text("extract", '{"test": true}')
        self.assertFalse(router._key_index_revoked("G-01"))
        self.assertFalse(router._model_budget_left(G01_38))
        self.assertGreater(router._model_blocked_until(G01_38),
                           router.clock())

    def test_429_blocks_briefly_without_revoking(self):
        router = self.router(order=[G01_LITE])
        behaviour = {"custom.google-g1": 429}
        with _FakeOtherTransports(router), _FakeKeyHTTP(behaviour):
            with self.assertRaises(ModelUnavailable):
                router.generate_text("extract", '{"test": true}')
        self.assertFalse(router._key_index_revoked("G-01"))
        self.assertFalse(router._model_budget_left(G01_LITE))

    def test_revocation_skips_the_whole_index_for_every_task(self):
        router = self.router()
        router._revoke_key_index("G-01", 401)
        self.assertFalse(router._model_budget_left(G01_LITE, "extract"))
        self.assertFalse(router._model_budget_left(G01_38, "match"))
        for model in (G02_LITE, G02_38, G03_LITE, G03_38,
                      G04_LITE, G04_38, G05_LITE, G05_38,
                      G06_LITE, G06_38, G07_LITE, G07_38):
            self.assertTrue(router._model_budget_left(model, "extract"))
            self.assertTrue(router._model_budget_left(model, "match"))


class StatusTests(RouterFixture):
    def test_status_rows_carry_key_index_and_per_key_usage(self):
        router = self.router()
        router._model_record(G01_LITE, 100)
        router._model_record(G01_LITE, 100)
        router._model_record(G01_38, 50)
        router._model_record(G02_38, 50)
        router._model_record(G07_LITE, 70)
        status = router.status()
        g01 = next(r for r in status if r.get("model") == G01_LITE)
        self.assertEqual(g01["provider"], "google-key")
        self.assertEqual(g01["key_index"], "G-01")
        self.assertFalse(g01["key_revoked"])
        self.assertEqual(g01["rpd_used"], 2)
        self.assertEqual(g01["tokens_used"], 200)
        g02 = next(r for r in status if r.get("model") == G02_38)
        self.assertEqual(g02["key_index"], "G-02")
        self.assertEqual(g02["rpd_used"], 1)
        g07 = next(r for r in status if r.get("model") == G07_LITE)
        self.assertEqual(g07["key_index"], "G-07")
        self.assertEqual(g07["rpd_used"], 1)
        self.assertEqual(g07["tokens_used"], 70)
        # Workspace Google rows are tagged "current".
        lite = next(r for r in status
                    if r.get("model") == "gemini-3.5-flash-lite"
                    and r.get("provider") == "google")
        self.assertEqual(lite["key_index"], "current")
        # The per-index summary follows the model rows.
        summary = next(r for r in status if "google_key_indexes" in r)
        by_index = {e["key_index"]: e
                    for e in summary["google_key_indexes"]}
        self.assertEqual(sorted(by_index),
                         ["G-01", "G-02", "G-03", "G-04", "G-05", "G-06",
                          "G-07", "current"])
        self.assertEqual(by_index["G-01"]["connector"], "custom.google-g1")
        self.assertEqual(by_index["G-02"]["connector"], "custom.google-g2")
        self.assertEqual(by_index["G-03"]["connector"], "custom.google-g3")
        self.assertEqual(by_index["G-04"]["connector"], "custom.google-g4")
        self.assertEqual(by_index["G-05"]["connector"], "custom.google-g5")
        self.assertEqual(by_index["G-06"]["connector"], "custom.google-g6")
        self.assertEqual(by_index["G-07"]["connector"], "custom.google-g7")
        self.assertFalse(by_index["G-01"]["revoked"])
        g01_models = {m["model"]: m for m in by_index["G-01"]["models"]}
        self.assertEqual(g01_models[G01_LITE]["rpd_used"], 2)
        self.assertEqual(g01_models[G01_38]["rpd_used"], 1)
        g07_models = {m["model"]: m for m in by_index["G-07"]["models"]}
        self.assertEqual(g07_models[G07_LITE]["rpd_used"], 1)
        # Per-index aggregates: calls today, quota used and remaining
        # against the per-key guardrails (5 models: 450 + 4 x 50 = 650).
        g01_summary = by_index["G-01"]
        self.assertEqual(g01_summary["calls_today"], 3)
        self.assertEqual(g01_summary["tokens_today"], 250)
        self.assertEqual(g01_summary["rpd_used"], 3)
        self.assertEqual(g01_summary["rpd_limit"], 650)
        self.assertEqual(g01_summary["rpd_remaining"], 647)
        g07_summary = by_index["G-07"]
        self.assertEqual(g07_summary["calls_today"], 1)
        self.assertEqual(g07_summary["rpd_remaining"], 649)
        # An untouched lane reports zero use and the full guardrail.
        g04_summary = by_index["G-04"]
        self.assertEqual(g04_summary["calls_today"], 0)
        self.assertEqual(g04_summary["rpd_used"], 0)
        self.assertEqual(g04_summary["rpd_limit"], 650)
        self.assertEqual(g04_summary["rpd_remaining"], 650)
        # The "current" (workspace key) entry: no google_router in
        # these tests, so its limits are unknown (None), not zero.
        current = by_index["current"]
        self.assertEqual(current["connector"], "workspace")
        self.assertFalse(current["revoked"])
        self.assertEqual(current["calls_today"], 0)
        self.assertEqual(current["models"], [])
        self.assertIsNone(current["rpd_limit"])
        self.assertIsNone(current["rpd_remaining"])

    def test_current_entry_aggregates_the_workspace_router_status(self):
        class _StubGoogleRouter:
            def status(self):
                return [
                    {"model": "gemini-3.1-flash-lite", "bucket": "b1",
                     "tasks": ["extract", "match"], "rpd_limit": 500,
                     "rpd_used": 2, "rpd_remaining": 498},
                    {"model": "gemini-3.5-flash-lite", "bucket": "b2",
                     "tasks": ["extract", "match"], "rpd_limit": 500,
                     "rpd_used": 7, "rpd_remaining": 493},
                    # Embedding is a workspace model but not a pool
                    # slot: it must not count toward the current entry.
                    {"model": "gemini-embedding-001", "bucket": "b3",
                     "tasks": ["embed"], "rpd_limit": 500,
                     "rpd_used": 40, "rpd_remaining": 460},
                ]

        router = MultiProviderRouter(_StubGoogleRouter(),
                                     db_path=self.db_path)
        status = router.status()
        summary = next(r for r in status if "google_key_indexes" in r)
        by_index = {e["key_index"]: e
                    for e in summary["google_key_indexes"]}
        current = by_index["current"]
        self.assertEqual(current["connector"], "workspace")
        self.assertEqual(current["calls_today"], 9)
        self.assertEqual(current["rpd_used"], 9)
        self.assertEqual(current["rpd_limit"], 1000)
        self.assertEqual(current["rpd_remaining"], 991)
        self.assertEqual([m["model"] for m in current["models"]],
                         ["gemini-3.1-flash-lite", "gemini-3.5-flash-lite"])

    def test_status_summary_shows_a_revocation(self):
        router = self.router()
        router._revoke_key_index("G-02", 401)
        status = router.status()
        g02 = next(r for r in status if r.get("model") == G02_LITE)
        self.assertTrue(g02["key_revoked"])
        summary = next(r for r in status if "google_key_indexes" in r)
        by_index = {e["key_index"]: e
                    for e in summary["google_key_indexes"]}
        self.assertTrue(by_index["G-02"]["revoked"])
        self.assertEqual(by_index["G-02"]["revoked_status_code"], 401)
        self.assertFalse(by_index["G-01"]["revoked"])
        self.assertFalse(by_index["G-07"]["revoked"])


class ReservationTests(RouterFixture):
    def test_grounding_reservation_still_holds_with_key_lanes(self):
        # The grounded model lives in catalog/gemini.py, which on the
        # live host carries the drift version defining
        # MARKET_GROUNDED_MODEL; a clean checkout has the older file
        # without it. Check it when present, never fail for its absence:
        # the router-side reservation below is what this branch owns.
        # (The G-01/G-02 suite imported it unguarded, so it errored on
        # a clean checkout; this guards it.)
        try:
            from catalog.gemini import MARKET_GROUNDED_MODEL
        except ImportError:
            MARKET_GROUNDED_MODEL = None
        if MARKET_GROUNDED_MODEL is not None:
            self.assertEqual(MARKET_GROUNDED_MODEL, RESERVED)
        self.assertNotIn(RESERVED, [m["model"] for m in GOOGLE_KEY_MODELS])
        self.assertNotIn(RESERVED, DEFAULT_ORDER)
        for order in TASK_ORDERS.values():
            self.assertNotIn(RESERVED, order)


if __name__ == "__main__":
    unittest.main()
