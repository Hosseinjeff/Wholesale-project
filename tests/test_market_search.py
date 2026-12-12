import json
import os
import tempfile
import unittest
from datetime import datetime
from pathlib import Path
from unittest.mock import patch
from zoneinfo import ZoneInfo

from catalog.gemini import GeminiError, MARKET_GROUNDED_MODEL, grounded_generate
from catalog.google_quota import (
    FreeGoogleRouter, GoogleModelUnavailable, ModelBudget, QuotaConfigurationError,
    QuotaDeferred, configured_model_budgets,
)
from catalog.market_search import (
    MARKET_BATCH_SIZE, build_market_search_prompt, extract_grounding_citations,
    market_search_identity, parse_market_search_response, resolve_grounding_url,
    search_market_batch, search_market_products,
)


def market_budget(model='gemini-2.5-flash', **overrides):
    values = dict(model=model, tasks=['market'], rpm=5, tpm=250000, rpd=500,
                  free_tier_verified=True, qualified=True)
    values.update(overrides)
    return ModelBudget.parse(values)


class Response:
    def __init__(self, data, status=200, headers=None):
        self.data, self.status_code = data, status
        self.headers = headers or {}

    def json(self):
        return self.data

    def close(self):
        pass


class Session:
    def __init__(self, *responses):
        self.responses = list(responses)
        self.calls = []
        self.get_responses = []

    def post(self, url, **kwargs):
        self.calls.append((url, kwargs))
        result = self.responses.pop(0)
        if isinstance(result, Exception):
            raise result
        return result

    def get(self, url, **kwargs):
        self.calls.append((url, kwargs))
        result = self.get_responses.pop(0)
        if isinstance(result, Exception):
            raise result
        return result


def grounded_response(records, uris=()):
    chunks = [{'web': {'uri': uri, 'title': 'shop page'}} for uri in uris]
    return {'candidates': [{'finishReason': 'STOP',
                            'content': {'parts': [{'text': json.dumps(records, ensure_ascii=False)}]},
                            'groundingMetadata': {'groundingChunks': chunks}}],
            'usageMetadata': {'promptTokenCount': 120}}


def one_record(index=0, **overrides):
    record = {'product_index': index, 'title': 'چای دوغزال ۵۰۰ گرم',
              'url': 'https://shop.example/tea', 'merchant': 'shop.example',
              'price': 2000000, 'regular_price': None, 'currency': 'TMN',
              'pack_count': 24}
    record.update(overrides)
    return record


class MarketConfigTests(unittest.TestCase):
    def test_market_is_a_valid_router_task(self):
        item = market_budget()
        self.assertEqual(item.tasks, ('market',))
        with self.assertRaises(QuotaConfigurationError):
            ModelBudget.parse(dict(model='x', tasks=['ocr'], rpm=1, tpm=1, rpd=1,
                                   free_tier_verified=True, qualified=True))

    def test_market_models_env_is_read(self):
        env = {'GOOGLE_FREE_ROUTING': '1', 'GOOGLE_FREE_MODELS': '[]',
               'GOOGLE_FREE_MARKET_MODELS': json.dumps([dict(
                   model='gemini-2.5-flash', tasks=['market'], rpm=5, tpm=250000,
                   rpd=500, free_tier_verified=True, qualified=True)])}
        with patch.dict(os.environ, env, clear=True):
            models = configured_model_budgets()
        self.assertEqual([(item.model, item.tasks, item.rpd) for item in models],
                         [('gemini-2.5-flash', ('market',), 500)])

    def test_market_task_merges_onto_an_existing_model_instead_of_duplicating_it(self):
        # The router rejects duplicate model names: when gemini-2.5-flash is
        # already configured for another task, 'market' extends that entry.
        existing = dict(model='gemini-2.5-flash', tasks=['extract'], rpm=5,
                        tpm=250000, rpd=20, free_tier_verified=True, qualified=True)
        market = dict(existing, tasks=['market'], rpd=500)
        env = {'GOOGLE_FREE_ROUTING': '1', 'GOOGLE_FREE_MODELS': json.dumps([existing]),
               'GOOGLE_FREE_MARKET_MODELS': json.dumps([market])}
        with patch.dict(os.environ, env, clear=True):
            models = configured_model_budgets()
        self.assertEqual(len(models), 1)
        self.assertEqual(models[0].tasks, ('extract', 'market'))

    def test_market_models_env_must_only_contain_market_models(self):
        env = {'GOOGLE_FREE_ROUTING': '1', 'GOOGLE_FREE_MODELS': '[]',
               'GOOGLE_FREE_MARKET_MODELS': json.dumps([dict(
                   model='gemini-2.5-flash', tasks=['extract'], rpm=5, tpm=250000,
                   rpd=500, free_tier_verified=True, qualified=True)])}
        with patch.dict(os.environ, env, clear=True):
            with self.assertRaises(QuotaConfigurationError):
                configured_model_budgets()


class MarketRouterTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.path = str(Path(self.temp.name) / 'quota.sqlite')
        self.now = datetime(2026, 11, 30, 12, tzinfo=ZoneInfo('UTC')).timestamp()
        self.environ = patch.dict(os.environ, {}, clear=True)
        self.environ.start()
        self.addCleanup(self.environ.stop)

    def router(self, *models, project='project-a'):
        return FreeGoogleRouter(self.path, project, models or [market_budget()],
                                clock=lambda: self.now)

    def test_market_task_routes_to_gemini_2_5_flash_and_enforces_rpd(self):
        router = self.router(market_budget(rpd=1))
        session = Session(Response(grounded_response([one_record()])))
        data, selected = router.request('market', {'contents': []}, session=session,
                                        api_key='<redacted>', model='gemini-2.5-flash')
        self.assertEqual(selected, 'gemini-2.5-flash')
        self.assertIn('candidates', data)
        with self.assertRaises(QuotaDeferred):
            router.reserve('market', 10, model='gemini-2.5-flash')

    def test_market_429_defers_and_404_reports_the_model_unavailable(self):
        router = self.router(market_budget())
        session = Session(Response({'error': {}}, status=429))
        with self.assertRaises(QuotaDeferred):
            router.request('market', {}, session=session, api_key='<redacted>',
                           model='gemini-2.5-flash')
        fresh = tempfile.TemporaryDirectory()
        self.addCleanup(fresh.cleanup)
        self.path = str(Path(fresh.name) / 'quota.sqlite')
        router = self.router(market_budget())
        session = Session(Response({}, status=404))
        with self.assertRaises(GoogleModelUnavailable):
            router.request('market', {}, session=session, api_key='<redacted>',
                           model='gemini-2.5-flash')


class GroundedGenerateTests(unittest.TestCase):
    def setUp(self):
        self.environ = patch.dict(os.environ, {}, clear=True)
        self.environ.start()
        self.addCleanup(self.environ.stop)

    def test_grounded_payload_carries_the_search_tool_and_market_task(self):
        session = Session(Response(grounded_response([one_record()])))
        data = grounded_generate('find tea', session=session, api_key='<redacted>')
        url, kwargs = session.calls[0]
        self.assertIn('gemini-2.5-flash', url)
        self.assertEqual(kwargs['json']['tools'], [{'googleSearch': {}}])
        self.assertEqual(kwargs['json']['generationConfig']['temperature'], 0)
        # Google rejects responseMimeType/responseSchema with the search
        # tool (400 INVALID_ARGUMENT, probed 2026-11-30): the prompt
        # demands JSON-only output instead.
        self.assertNotIn('responseMimeType', kwargs['json']['generationConfig'])
        self.assertNotIn('responseSchema', kwargs['json']['generationConfig'])
        self.assertIn('candidates', data)
        self.assertIn('groundingMetadata', data['candidates'][0])
        self.assertEqual(MARKET_GROUNDED_MODEL, 'gemini-2.5-flash')

    def test_grounded_generate_rejects_an_empty_prompt_and_a_missing_key(self):
        with self.assertRaises(GeminiError):
            grounded_generate('  ', session=Session(), api_key='<redacted>')
        with self.assertRaises(GeminiError):
            grounded_generate('find tea', session=Session(), api_key='')

    def test_grounded_generate_surfaces_quota_deferral(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        path = str(Path(temp.name) / 'quota.sqlite')
        env = {'GOOGLE_FREE_ROUTING': '1',
               'GOOGLE_QUOTA_DB_PATH': path,
               'GOOGLE_QUOTA_PROJECT': 'project-a',
               'GOOGLE_FREE_MODELS': '[]',
               'GOOGLE_FREE_MARKET_MODELS': json.dumps([dict(
                   model='gemini-2.5-flash', tasks=['market'], rpm=5, tpm=250000,
                   rpd=1, free_tier_verified=True, qualified=True)])}
        with patch.dict(os.environ, env):
            router = FreeGoogleRouter(path, 'project-a', [market_budget(rpd=1)])
            router.reserve('market', 10)
            with self.assertRaises(QuotaDeferred):
                grounded_generate('find tea', session=Session(), api_key='<redacted>')


class MarketSearchDriverTests(unittest.TestCase):
    def test_prompt_names_each_product_and_forbids_invented_prices(self):
        identities = [market_search_identity('چای دوغزال ۵۰۰ گرم', brand='دوغزال',
                                             size='500 گرم', pack_count=24),
                      market_search_identity('قند شکسته درجه یک ۵ کیلویی')]
        prompt = build_market_search_prompt(identities)
        self.assertIn('چای دوغزال ۵۰۰ گرم', prompt)
        self.assertIn('قیمت خرید', prompt)
        self.assertIn('(pack of 24 units)', prompt)
        self.assertIn('never guess or invent a price', prompt)
        self.assertIn('never a google.com or vertexaisearch redirect link', prompt)
        with self.assertRaises(GeminiError):
            build_market_search_prompt([])
        with self.assertRaises(GeminiError):
            market_search_identity('   ')

    def test_grounding_redirect_url_resolves_to_the_real_shop_page(self):
        redirect = 'https://vertexaisearch.cloud.google.com/grounding-api-redirect/TOKEN'
        session = Session()
        session.get_responses = [
            Response({}, status=302, headers={'location': 'https://shop.example/tea'}),
            Response({}, status=200),
        ]
        self.assertEqual(resolve_grounding_url(redirect, session), 'https://shop.example/tea')
        # A non-redirect URL passes through untouched, with no fetch.
        session = Session()
        self.assertEqual(resolve_grounding_url('https://shop.example/tea', session),
                         'https://shop.example/tea')
        self.assertEqual(session.calls, [])
        # An unresolvable redirect yields None.
        session = Session()
        session.get_responses = [Response({}, status=404)]
        self.assertIsNone(resolve_grounding_url(redirect, session))

    def test_parse_resolves_a_redirect_citation_and_drops_an_unresolvable_one(self):
        identities = [market_search_identity('چای دوغزال ۵۰۰ گرم')]
        redirect = 'https://vertexaisearch.cloud.google.com/grounding-api-redirect/TOKEN'
        session = Session()
        session.get_responses = [
            Response({}, status=302, headers={'location': 'https://shop.example/tea'}),
            Response({}, status=200),
        ]
        results = parse_market_search_response(
            grounded_response([one_record(0, url=redirect)]), identities, session=session)
        self.assertTrue(results[0]['found'])
        self.assertEqual(results[0]['quote']['url'], 'https://shop.example/tea')
        session = Session()
        session.get_responses = [Response({}, status=404)]
        results = parse_market_search_response(
            grounded_response([one_record(0, url=redirect)]), identities, session=session)
        self.assertFalse(results[0]['found'])
        self.assertIsNone(results[0]['quote'])

    def test_parse_keeps_quotes_and_citations_and_nulls_missing_products(self):
        identities = [market_search_identity('چای دوغزال ۵۰۰ گرم'),
                      market_search_identity('قند شکسته')]
        response = grounded_response([one_record(0)], uris=['https://shop.example/tea'])
        results = parse_market_search_response(response, identities)
        self.assertEqual(len(results), 2)
        self.assertTrue(results[0]['found'])
        self.assertEqual(results[0]['quote']['url'], 'https://shop.example/tea')
        self.assertTrue(results[0]['grounded'])
        self.assertEqual(results[0]['grounding']['uris'], ['https://shop.example/tea'])
        self.assertFalse(results[1]['found'])
        self.assertIsNone(results[1]['quote'])

    def test_parse_rejects_malformed_and_unfinished_responses(self):
        identities = [market_search_identity('چای')]
        with self.assertRaises(GeminiError):
            parse_market_search_response({'candidates': []}, identities)
        unfinished = grounded_response([one_record()])
        unfinished['candidates'][0]['finishReason'] = 'MAX_TOKENS'
        with self.assertRaises(GeminiError):
            parse_market_search_response(unfinished, identities)
        empty = grounded_response([])
        empty['candidates'][0]['content']['parts'] = [{'text': 'not json'}]
        with self.assertRaises(GeminiError):
            parse_market_search_response(empty, identities)

    def test_grounding_citations_keep_only_https_pages(self):
        response = grounded_response([], uris=['https://shop.example/a'])
        response['candidates'][0]['groundingMetadata']['groundingChunks'].append(
            {'web': {'uri': 'http://plain.example/b', 'title': 'plain'}})
        self.assertEqual([item['uri'] for item in
                          extract_grounding_citations(response)], ['https://shop.example/a'])

    def test_batch_driver_splits_five_per_prompt(self):
        identities = [market_search_identity(f'product {index}') for index in range(10)]
        calls = []

        def fake_generate(prompt, *, session=None, api_key=None, model=None):
            calls.append(prompt)
            start = (len(calls) - 1) * MARKET_BATCH_SIZE
            records = [one_record(index, title=f'product {start + index}',
                                  url=f'https://shop.example/{start + index}')
                       for index in range(MARKET_BATCH_SIZE)]
            return grounded_response(records)

        with patch('catalog.market_search.grounded_generate', side_effect=fake_generate):
            results = search_market_products(identities, api_key='<redacted>')
        self.assertEqual(len(calls), 2)
        self.assertEqual(MARKET_BATCH_SIZE, 5)
        self.assertEqual(len(results), 10)
        self.assertTrue(all(item['found'] for item in results))
        self.assertIn('product 0', calls[0])
        self.assertIn('product 5', calls[1])

    def test_batch_driver_rejects_an_out_of_range_batch_size(self):
        with self.assertRaises(GeminiError):
            search_market_products([market_search_identity('چای')], batch_size=0)

    def test_search_batch_uses_the_grounded_model_by_default(self):
        seen = {}

        def fake_generate(prompt, *, session=None, api_key=None, model=None):
            seen['model'] = model
            return grounded_response([one_record(0)])

        with patch('catalog.market_search.grounded_generate', side_effect=fake_generate):
            search_market_batch([market_search_identity('چای')], api_key='<redacted>')
        self.assertEqual(seen['model'], 'gemini-2.5-flash')


class MarketSearchRouteTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.path = str(Path(self.temp.name) / 'pipeline.sqlite')
        self.env = patch.dict(os.environ, {
            'PIPELINE_DB_PATH': self.path,
            'REFERENCE_OWNER_IDS': 'wp:7',
            'REFERENCE_BRIDGE_TOKEN': 'synthetic-bridge-token-0123456789',
        })
        self.env.start()
        self.addCleanup(self.env.stop)
        self.headers = {'X-Molavi-Reference-Token': 'synthetic-bridge-token-0123456789',
                        'X-Molavi-Actor': 'wp:7'}

    def test_market_search_route_returns_the_raw_grounded_response(self):
        import app as app_module
        payload = grounded_response([one_record()])
        with patch('catalog.gemini.grounded_generate', return_value=payload) as generate:
            response = app_module.app.test_client().post(
                '/pipeline/market-search', headers=self.headers,
                json={'prompt': 'find tea'})
        self.assertEqual(response.status_code, 200)
        data = response.get_json()
        self.assertTrue(data['ok'])
        self.assertEqual(data['response'], payload)
        self.assertEqual(data['model'], 'gemini-2.5-flash')
        generate.assert_called_once()
        self.assertEqual(generate.call_args.kwargs.get('model'), None)

    def test_market_search_route_requires_owner_auth_and_a_prompt(self):
        import app as app_module
        client = app_module.app.test_client()
        self.assertEqual(client.post('/pipeline/market-search',
                                     json={'prompt': 'find tea'}).status_code, 401)
        self.assertEqual(client.post('/pipeline/market-search', headers={
            **self.headers, 'X-Molavi-Actor': 'wp:8'},
            json={'prompt': 'find tea'}).status_code, 403)
        self.assertEqual(client.post('/pipeline/market-search', headers=self.headers,
                                     json={}).status_code, 400)
        self.assertEqual(client.post('/pipeline/market-search', headers=self.headers,
                                     json={'prompt': 'x', 'extra': 1}).status_code, 400)

    def test_market_search_route_reports_quota_deferral_without_a_model_call(self):
        import app as app_module
        from catalog.google_quota import QuotaDeferred
        with patch('catalog.gemini.grounded_generate',
                   side_effect=QuotaDeferred(1234567890.0)):
            response = app_module.app.test_client().post(
                '/pipeline/market-search', headers=self.headers,
                json={'prompt': 'find tea'})
        self.assertEqual(response.status_code, 200)
        self.assertEqual(response.get_json()['error'], 'market_search_deferred')

    def test_market_search_route_reports_model_failure_without_a_model_call(self):
        import app as app_module
        with patch('catalog.gemini.grounded_generate', side_effect=GeminiError('nope')):
            response = app_module.app.test_client().post(
                '/pipeline/market-search', headers=self.headers,
                json={'prompt': 'find tea'})
        self.assertEqual(response.status_code, 200)
        self.assertEqual(response.get_json()['error'], 'market_search_failed')


if __name__ == '__main__':
    unittest.main()
