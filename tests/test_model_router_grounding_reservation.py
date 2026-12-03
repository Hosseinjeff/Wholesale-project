"""gemini-2.5-flash is reserved for grounding ONLY (owner decision 2026-12-01).

2.5-flash is the only free model that grounds (~16 grounded prompts/day,
Pacific reset 11:30 Tehran). Extract/match have substitutes (Groq, NVIDIA
NIM, OpenRouter, Cloudflare, Pollinations); grounding has none. One model
is one shared quota bucket across tasks (google_quota.py), so an
extract/match call on 2.5-flash would spend grounding budget — and a
grounding 429 blocks the whole 2.5-flash bucket until reset.

Which list governs live routing: the FreeGoogleRouter's configured budgets
(Railway env vars GOOGLE_FREE_MODELS / GOOGLE_FREE_MATCH_MODELS /
GOOGLE_FREE_MARKET_MODELS), NOT model_router.py's GOOGLE_MODELS. The pool
order only decides whether a Google slot is tried; the FreeGoogleRouter
picks the actual Google model from its env config. Both layers are
asserted here:
  - the pool config no longer lists 2.5-flash for extract/match;
  - with the LIVE Railway config (fetched 2026-12-01, embedded below),
    extract/match never select 2.5-flash, even when every non-Google
    provider is down;
  - a grounded market-search call still uses 2.5-flash;
  - the quota ledger shows 2.5-flash with only the 'market' task.
Run: python3 -m unittest tests.test_model_router_grounding_reservation -v
from the host-tree root. No network, no keys, no live services.
"""
import json
import os
import re
import sqlite3
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

from catalog.google_quota import (
    FreeGoogleRouter, configured_model_budgets,
)
from catalog.model_router import (
    DEFAULT_ORDER, GOOGLE_MODELS, MultiProviderRouter,
)

# Live Railway staging config, fetched 2026-12-01 via the Railway
# variables query (service Wholesale-project-staging, environment
# da7513fc-47f3-42f9-91dc-c3827895b49f). 2.5-flash is ABSENT from
# GOOGLE_FREE_MODELS and present ONLY in GOOGLE_FREE_MARKET_MODELS —
# that is what makes the reservation hold on the live path. If Railway
# ever regains a 2.5-flash extract/match entry, the adversarial test
# below (test_env_var_governs_google_selection) shows the router WOULD
# select it — the env var is the governing list.
LIVE_GOOGLE_FREE_MODELS = json.dumps([
    {"model": "gemini-3.5-flash-lite", "tasks": ["extract", "match"],
     "rpm": 3, "tpm": 50000, "rpd": 50,
     "free_tier_verified": True, "qualified": True},
    {"model": "gemini-3.1-flash-lite", "tasks": ["extract", "match"],
     "rpm": 12, "tpm": 200000, "rpd": 450,
     "free_tier_verified": True, "qualified": True},
    {"model": "gemini-embedding-001", "api": "embed", "tasks": ["embed"],
     "rpm": 80, "tpm": 27000, "rpd": 950, "reserve_rpd": 50,
     "free_tier_verified": True, "qualified": True},
])
LIVE_GOOGLE_FREE_MATCH_MODELS = json.dumps([
    {"model": "gemma-4-26b-a4b-it", "api": "generate_choice",
     "rpm": 12, "tpm": 15000, "rpd": 14000, "tasks": ["match"],
     "free_tier_verified": True, "qualified": True},
    {"model": "gemma-4-31b-it", "api": "generate_choice",
     "rpm": 12, "tpm": 15000, "rpd": 14000, "tasks": ["match"],
     "free_tier_verified": True, "qualified": True},
    {"model": "gemini-decision-1", "api": "decide",
     "rpm": 8, "tpm": 30000, "rpd": 9500, "tasks": ["match"],
     "free_tier_verified": True, "qualified": True},
])
LIVE_GOOGLE_FREE_EMBED_MODELS = json.dumps([
    {"model": "gemini-embedding-2", "tasks": ["embed"], "api": "embed",
     "rpm": 15, "tpm": 15000, "rpd": 500,
     "qualified": True, "free_tier_verified": True, "reserve_rpd": 40},
])
LIVE_GOOGLE_FREE_MARKET_MODELS = json.dumps([
    {"model": "gemini-2.5-flash", "tasks": ["market"],
     "rpm": 5, "tpm": 250000, "rpd": 500,
     "free_tier_verified": True, "qualified": True},
])

RESERVED = "gemini-2.5-flash"


def _generation_response(text='{"ok": true}'):
    return _FakeResponse({'candidates': [{'finishReason': 'STOP',
                                          'content': {'parts': [{'text': text}]}}]})


class _FakeResponse:
    def __init__(self, data, status=200):
        self.data, self.status_code = data, status

    def json(self):
        return self.data


class _FakeSession:
    """Records every model URL the router actually calls."""

    def __init__(self):
        self.calls = []

    def post(self, url, **kwargs):
        self.calls.append(url)
        return _generation_response()

    def called_models(self):
        models = []
        for url in self.calls:
            match = re.search(r'/models/([^:/]+):', url)
            models.append(match.group(1) if match else url)
        return models


class ReservationFixture(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.db_path = str(Path(self.temp.name) / 'quota.sqlite')
        self.router_db = str(Path(self.temp.name) / 'router.sqlite')
        self.environ = patch.dict(os.environ, {
            'GOOGLE_FREE_ROUTING': '1',
            'GOOGLE_FREE_MODELS': LIVE_GOOGLE_FREE_MODELS,
            'GOOGLE_FREE_MATCH_MODELS': LIVE_GOOGLE_FREE_MATCH_MODELS,
            'GOOGLE_FREE_EMBED_MODELS': LIVE_GOOGLE_FREE_EMBED_MODELS,
            'GOOGLE_FREE_MARKET_MODELS': LIVE_GOOGLE_FREE_MARKET_MODELS,
            'GOOGLE_QUOTA_DB_PATH': self.db_path,
            'GOOGLE_QUOTA_PROJECT': 'test-project',
        }, clear=True)
        self.environ.start()
        self.addCleanup(self.environ.stop)
        self.session = _FakeSession()

    def google_router(self):
        return FreeGoogleRouter(self.db_path, 'test-project',
                                configured_model_budgets())

    def pool_router(self, google_router=None):
        return MultiProviderRouter(google_router, db_path=self.router_db)

    def block_non_google(self, router):
        for model, cfg in router._pool.items():
            if cfg['provider'] != 'google':
                router._model_block(model, 3600)


class ReservationTests(ReservationFixture):
    def test_2_5_flash_absent_from_extract_match_pool(self):
        self.assertNotIn(RESERVED, [m['model'] for m in GOOGLE_MODELS])
        self.assertNotIn(RESERVED, DEFAULT_ORDER)
        for entry in GOOGLE_MODELS:
            self.assertNotEqual(entry['model'], RESERVED)
        self.assertNotIn(RESERVED, [m['model'] for m in GOOGLE_MODELS
                                     if 'extract' in m['tasks']
                                     or 'match' in m['tasks']])

    def test_extract_never_selects_2_5_flash_when_other_providers_down(self):
        router = self.pool_router(self.google_router())
        self.block_non_google(router)
        text, used = router.generate_text(
            'extract', '{"test": true}', session=self.session,
            api_key='test-key')
        self.assertEqual(json.loads(text), {'ok': True})
        self.assertNotEqual(used, RESERVED)
        self.assertIn(used, ('gemini-3.5-flash-lite', 'gemini-3.1-flash-lite'))
        self.assertEqual(self.session.called_models(), [used])

    def test_match_never_selects_2_5_flash_when_other_providers_down(self):
        router = self.pool_router(self.google_router())
        self.block_non_google(router)
        text, used = router.generate_text(
            'match', '{"test": true}', session=self.session,
            api_key='test-key')
        self.assertEqual(json.loads(text), {'ok': True})
        self.assertNotEqual(used, RESERVED)
        self.assertIn(used, ('gemini-3.5-flash-lite', 'gemini-3.1-flash-lite'))
        self.assertEqual(self.session.called_models(), [used])

    def test_grounding_still_uses_2_5_flash(self):
        from catalog.gemini import grounded_generate
        data = grounded_generate('{"test": true}', session=self.session,
                                 api_key='test-key')
        self.assertEqual(data['candidates'][0]['finishReason'], 'STOP')
        self.assertEqual(self.session.called_models(), [RESERVED])

    def test_quota_ledger_2_5_flash_market_only(self):
        router = self.pool_router(self.google_router())
        self.block_non_google(router)
        router.generate_text('extract', '{"test": true}',
                             session=self.session, api_key='test-key')
        from catalog.gemini import grounded_generate
        grounded_generate('{"test": true}', session=self.session,
                          api_key='test-key')
        # Ledger: 2.5-flash rows exist only for the market task.
        db = sqlite3.connect(self.db_path)
        try:
            rows = db.execute(
                'SELECT model, task FROM google_quota_requests').fetchall()
        finally:
            db.close()
        self.assertTrue(any(m == RESERVED and t == 'market' for m, t in rows))
        self.assertFalse(any(m == RESERVED and t in ('extract', 'match')
                             for m, t in rows))
        # Config: 2.5-flash carries only the market task.
        status = {row['model']: row for row in self.google_router().status()}
        self.assertEqual(status[RESERVED]['tasks'], ['market'])

    def test_env_var_governs_google_selection(self):
        # Adversarial control: if 2.5-flash were re-added to
        # GOOGLE_FREE_MODELS for extract/match, the FreeGoogleRouter
        # WOULD select it — the env var, not the pool list, governs
        # which Google model is actually called. This is why the live
        # Railway value (2.5-flash absent) is load-bearing.
        adversarial = json.loads(LIVE_GOOGLE_FREE_MODELS)
        adversarial.insert(0, {"model": RESERVED,
                               "tasks": ["extract", "match"],
                               "rpm": 5, "tpm": 250000, "rpd": 500,
                               "free_tier_verified": True,
                               "qualified": True})
        with patch.dict(os.environ,
                        {'GOOGLE_FREE_MODELS': json.dumps(adversarial)}):
            router = self.pool_router(self.google_router())
            self.block_non_google(router)
            _text, used = router.generate_text(
                'extract', '{"test": true}', session=self.session,
                api_key='test-key')
        self.assertEqual(used, RESERVED)


if __name__ == '__main__':
    unittest.main()
