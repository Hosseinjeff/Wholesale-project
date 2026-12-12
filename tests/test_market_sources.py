import json
import os
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

from catalog.market_sources import (
    MarketSourceError, MarketSourceRateLimited, extract_snippet_price,
    fetch_digikala, fetch_emalls, fetch_torob, fetch_tavily_keyless,
    identity_query, match_rows, normalize_fa, parse_pack_count,
    parse_weight_grams, reset_pacer_for_tests, search_market_sources,
    search_market_sources_for_identity, title_matches,
)


class FakeClock:
    def __init__(self, start=1000000.0):
        self.now = start

    def __call__(self):
        return self.now

    def sleep(self, seconds):
        self.now += seconds


class Response:
    def __init__(self, data=None, text='', status=200):
        self._data = data
        self.text = text
        self.status_code = status
        self.headers = {}

    def json(self):
        if self._data is None:
            raise ValueError('no json')
        return self._data

    def close(self):
        pass


class Session:
    """Fake requests session: handlers keyed by URL substring, in order."""

    def __init__(self):
        self.calls = []
        self.handlers = []

    def on(self, substring, response):
        self.handlers.append((substring, response))
        return self

    def _respond(self, method, url, **kwargs):
        self.calls.append((method, url, kwargs))
        for substring, response in self.handlers:
            if substring in url:
                if isinstance(response, Exception):
                    raise response
                return response
        raise AssertionError(f'no fake handler for {method} {url}')

    def get(self, url, **kwargs):
        return self._respond('GET', url, **kwargs)

    def post(self, url, **kwargs):
        return self._respond('POST', url, **kwargs)


TUNA = {'terms': ['تن', 'ماهی', 'مکنزی'], 'sizes': {'weight': '180 گرم'}, 'pack_count': 1}
TUNA_PACK24 = {'terms': ['تن', 'ماهی', 'گالکسی'], 'sizes': {'weight': '180 گرم'}, 'pack_count': 24}
TEA = {'terms': ['چای', 'دوغزال'], 'sizes': {'weight': '500 گرم'}, 'pack_count': 1}


class PacingTestCase(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.env = patch.dict(os.environ, {
            'MOLAVI_MARKET_SOURCES_STATE_PATH':
                str(Path(self.temp.name) / 'pacing.json'),
        })
        self.env.start()
        self.addCleanup(self.env.stop)
        reset_pacer_for_tests()
        self.clock = FakeClock()

    def tearDown(self):
        reset_pacer_for_tests()


class MatcherTests(PacingTestCase):
    def test_normalize_digits_letters_half_space_and_ton(self):
        self.assertEqual(normalize_fa('کنسرو ماهی تون ۱۸۰ گرم'),
                         'کنسرو ماهی تن 180 گرم')
        self.assertEqual(normalize_fa('تک‌نفره'), 'تک نفره')
        self.assertEqual(normalize_fa('چای دوغزال'), 'چای دوغزال')

    def test_parse_weight_grams(self):
        self.assertEqual(parse_weight_grams('چای 500 گرم'), 500)
        self.assertEqual(parse_weight_grams('چای 500گرم'), 500)
        self.assertEqual(parse_weight_grams('روغن 1 کیلوگرم'), 1000)
        self.assertEqual(parse_weight_grams('شیر 1 لیتر'), 1000)
        self.assertIsNone(parse_weight_grams('تن ماهی مکنزی'))

    def test_parse_pack_count(self):
        self.assertEqual(parse_pack_count('تن ماهی 180 گرم بسته 24 عددی'), 24)
        self.assertEqual(parse_pack_count('عسل 20 گرمی 60 عددی'), 60)
        self.assertEqual(parse_pack_count('تن ماهی مکنزی 180 گرم'), 1)

    def test_title_matches_requires_every_term(self):
        self.assertTrue(title_matches('کنسرو ماهی تن مکنزی 180 گرم', TUNA))
        self.assertFalse(title_matches('کنسرو ماهی تن محفل 180 گرم', TUNA))

    def test_title_matches_rejects_wrong_weight_and_pack(self):
        self.assertFalse(title_matches('کنسرو ماهی تن مکنزی 150 گرم', TUNA))
        self.assertFalse(title_matches('کنسرو ماهی تن مکنزی 180 گرم بسته 12 عددی', TUNA))
        self.assertTrue(title_matches('کنسرو ماهی تن گالکسی 180 گرم بسته 24 عددی', TUNA_PACK24))

    def test_title_matches_fails_closed_without_a_verifiable_weight(self):
        # The title carries no weight at all: same form cannot be verified.
        self.assertFalse(title_matches('کنسرو ماهی تن مکنزی', TUNA))

    def test_title_matches_treats_ton_as_ten(self):
        self.assertTrue(title_matches('کنسرو ماهی تون مکنزی 180 گرم', TUNA))

    def test_identity_query_joins_terms_and_sizes(self):
        self.assertEqual(identity_query(TUNA), 'تن ماهی مکنزی 180 گرم')


class TorobTests(PacingTestCase):
    def torob_payload(self, results):
        return {'results': results, 'count': len(results)}

    def test_fetch_skips_ads_and_keeps_real_rows(self):
        session = Session().on('api.torob.com', Response(self.torob_payload([
            {'name1': 'تبلیغ دیگر', 'price': 1000, 'is_adv': True,
             'web_client_absolute_url': '/p/ad-uuid/x/'},
            {'name1': 'تن ماهی مکنزی 180 گرم در روغن گیاهی', 'price': 247000,
             'price_text': 'از ۲۴۷٫۰۰۰ تومان', 'shop_text': 'در ۱۲ فروشگاه',
             'web_client_absolute_url': '/p/aaa156c2-0b25-409e-84c7-5c9350ed3dd0/x/'},
        ])))
        rows = fetch_torob('تن ماهی مکنزی', session=session,
                           sleep=self.clock.sleep, clock=self.clock)
        self.assertEqual(len(rows), 1)
        self.assertEqual(rows[0]['price'], 247000)
        self.assertEqual(rows[0]['provider'], 'torob')
        self.assertTrue(rows[0]['url'].startswith('https://torob.com/p/'))
        self.assertIn('torob.com', session.calls[0][1])

    def test_fetch_490_is_rate_limited_not_a_crash(self):
        session = Session().on('api.torob.com', Response(status=490))
        with self.assertRaises(MarketSourceRateLimited):
            fetch_torob('تن ماهی مکنزی', session=session,
                        sleep=self.clock.sleep, clock=self.clock)

    def test_fetch_rejects_a_non_json_payload(self):
        session = Session().on('api.torob.com', Response(data=None))
        with self.assertRaises(MarketSourceError):
            fetch_torob('تن ماهی مکنزی', session=session,
                        sleep=self.clock.sleep, clock=self.clock)


class DigikalaTests(PacingTestCase):
    def v2_payload(self, products):
        widgets = [{'type': 'product', 'data': product} for product in products]
        return {'data': {'widgets': [{'type': 'vertical_product_listing',
                                      'data': {'widgets': widgets}}]}}

    def product(self, product_id, title, selling_price, seller='دیجی‌کالا'):
        return {'id': product_id, 'title_fa': title,
                'default_variant': {'price': {'selling_price': selling_price},
                                    'seller': {'title': seller}}}

    def test_fetch_converts_rial_to_toman(self):
        payload = self.v2_payload([
            self.product(11097090, 'کنسرو ماهی تن مکنزی - 150 گرم', 2622000)])
        session = Session().on('discovery/api/v2/search', Response(payload))
        session.on('fresh/v1/search', Response({'data': {'products': []}}))
        rows = fetch_digikala('تن ماهی مکنزی', session=session,
                              sleep=self.clock.sleep, clock=self.clock)
        self.assertEqual(len(rows), 1)
        self.assertEqual(rows[0]['price'], 262200)  # Rial / 10 = تومان.
        self.assertEqual(rows[0]['url'],
                         'https://www.digikala.com/product/dkp-11097090/')
        self.assertEqual(rows[0]['provider'], 'digikala')

    def test_fresh_is_a_second_pass_and_its_failure_loses_nothing(self):
        payload = self.v2_payload([
            self.product(1, 'چای ساده دوغزال - 500 گرم', 22400000)])
        fresh = {'data': {'products': [
            self.product(2, 'قند شکسته ممتاز دولیتل - 900 گرم', 1890000)]}}
        session = Session().on('discovery/api/v2/search', Response(payload))
        session.on('fresh/v1/search', Response(fresh))
        rows = fetch_digikala('چای دوغزال', session=session,
                              sleep=self.clock.sleep, clock=self.clock)
        self.assertEqual({row['price'] for row in rows}, {2240000, 189000})

        session = Session().on('discovery/api/v2/search', Response(payload))
        session.on('fresh/v1/search', Response(status=500))
        rows = fetch_digikala('چای دوغزال', session=session,
                              sleep=self.clock.sleep, clock=self.clock)
        self.assertEqual(len(rows), 1)
        self.assertEqual(rows[0]['price'], 2240000)

    def test_fetch_429_is_rate_limited(self):
        session = Session().on('discovery/api/v2/search', Response(status=429))
        with self.assertRaises(MarketSourceRateLimited):
            fetch_digikala('تن ماهی مکنزی', session=session,
                           sleep=self.clock.sleep, clock=self.clock)


class TavilyTests(PacingTestCase):
    def test_fetch_uses_keyless_mode_and_reads_snippet_prices(self):
        payload = {'results': [
            {'title': 'تن ماهی مکنزی 180 گرم', 'url': 'https://shop.example/tuna',
             'content': 'تن ماهی مکنزی 180 گرم — قیمت 247,000 تومان در فروشگاه.'},
            {'title': 'تن ماهی محفل 180 گرم', 'url': 'https://shop.example/other',
             'content': 'بدون قیمت اینجا.'},
        ]}
        session = Session().on('api.tavily.com/search', Response(payload))
        rows = fetch_tavily_keyless('تن ماهی مکنزی', session=session,
                                    sleep=self.clock.sleep, clock=self.clock)
        self.assertEqual(len(rows), 1)
        self.assertEqual(rows[0]['price'], 247000)
        self.assertEqual(rows[0]['provider'], 'tavily')
        self.assertEqual(rows[0].get('verified'), 'snippet')
        method, url, kwargs = session.calls[0]
        self.assertEqual(kwargs['headers'].get('X-Tavily-Access-Mode'), 'keyless')
        self.assertNotIn('Authorization', kwargs['headers'])
        self.assertEqual(kwargs['json']['query'], 'تن ماهی مکنزی قیمت خرید')

    def test_snippet_price_converts_rial_and_rejects_bare_numbers(self):
        self.assertEqual(extract_snippet_price('قیمت 2,470,000 ریال'), 247000)
        self.assertEqual(extract_snippet_price('از ۱٬۴۵۴٬۰۰۰ تومان'), 1454000)
        self.assertIsNone(extract_snippet_price('24 عددی در بسته، 180 گرم'))
        self.assertIsNone(extract_snippet_price(''))

    def test_snippet_price_reads_thousand_and_million_forms(self):
        self.assertEqual(extract_snippet_price('قیمت 290 هزار تومان'), 290000)
        self.assertEqual(extract_snippet_price('1.5 میلیون تومان'), 1500000)
        self.assertEqual(extract_snippet_price('قیمت ۲۴۷ هزار تومان'), 247000)

    def test_snippet_price_reads_half_space_numbers_and_from_ranges(self):
        # Real snippet shape: "از 237‌,200 تومان الی 299‌,000 تومان" — the
        # thousands separator carries a half-space inside the number.
        self.assertEqual(
            extract_snippet_price('از 237\u200c,200 تومان الی 299\u200c,000 تومان'),
            237200)

    def test_snippet_price_prefers_the_price_after_qeymat(self):
        # A small fee fragment must not win over the real listing price.
        self.assertEqual(
            extract_snippet_price('هزینه ارسال 200 تومان، قیمت 247,000 تومان'),
            247000)
        self.assertEqual(
            extract_snippet_price('قیمت 247,000 تومان، تخفیف 5,000 تومان'),
            247000)

    def test_snippet_price_takes_the_largest_amount_without_qeymat(self):
        self.assertEqual(
            extract_snippet_price('ارسال 50,000 تومان، 247,000 تومان'), 247000)

    def test_snippet_price_rejects_tiny_fragments(self):
        self.assertIsNone(extract_snippet_price('فقط 5 تومان'))
        self.assertIsNone(extract_snippet_price('200 تومان تخفیف'))

    def test_fetch_429_is_rate_limited(self):
        session = Session().on('api.tavily.com/search', Response(status=429))
        with self.assertRaises(MarketSourceRateLimited):
            fetch_tavily_keyless('تن ماهی مکنزی', session=session,
                                 sleep=self.clock.sleep, clock=self.clock)


class EmallsTests(PacingTestCase):
    HTML = ('<div class="prd"><a class="prd-name" href="/مشخصات_تن-ماهی-مکنزی~id~1">'
            'تن ماهی مکنزی ۱۸۰ گرمی – باکس ۲۴ عددی</a>'
            '<div class="prd-price">۵,۹۰۰,۰۰۰</div></div>'
            '<div class="prd"><a class="prd-name" href="/مشخصات_x~id~2">'
            'تن ماهی محفل 180 گرمی</a><div class="prd-price"></div></div>')

    def test_parse_skips_out_of_stock_blocks(self):
        session = Session().on('emalls.ir', Response(text=self.HTML))
        rows = fetch_emalls('تن ماهی مکنزی', TUNA_PACK24, session=session,
                            sleep=self.clock.sleep, clock=self.clock)
        self.assertEqual(len(rows), 1)
        self.assertEqual(rows[0]['price'], 5900000)
        self.assertTrue(rows[0]['url'].startswith('https://emalls.ir/'))

    def test_parse_decodes_html_entities(self):
        # The real Emalls list page entity-encodes href, title and price.
        entity_html = (
            '<div class="prd"><a class="prd-name" href="/&#x645;&#x634;&#x62E;&#x635;&#x627;&#x62A;_'
            '&#x62A;&#x646;-&#x645;&#x627;&#x647;&#x6CC;-&#x645;&#x6A9;&#x646;&#x632;&#x6CC;-&#x6F1;&#x6F8;&#x6F0;-'
            '&#x6AF;&#x631;&#x645;&#x6CC;-&#x2013;-&#x628;&#x627;&#x6A9;&#x633;-&#x6F2;&#x6F4;-&#x639;&#x62F;&#x62F;&#x6CC;'
            '~id~10833637" target="_blank">&#x62A;&#x646; &#x645;&#x627;&#x647;&#x6CC; &#x645;&#x6A9;&#x646;&#x632;&#x6CC; '
            '&#x6F1;&#x6F8;&#x6F0; &#x6AF;&#x631;&#x645;&#x6CC; &#x2013; &#x628;&#x627;&#x6A9;&#x633; &#x6F2;&#x6F4; '
            '&#x639;&#x62F;&#x62F;&#x6CC;</a>'
            '<div class="prd-price"><span>&#x6F5;,&#x6F9;&#x6F0;&#x6F0;,&#x6F0;&#x6F0;&#x6F0;</span>'
            ' <small class="unit"></small></div></div>')
        session = Session().on('emalls.ir', Response(text=entity_html))
        rows = fetch_emalls('تن ماهی مکنزی', TUNA_PACK24, session=session,
                            sleep=self.clock.sleep, clock=self.clock)
        self.assertEqual(len(rows), 1)
        self.assertEqual(rows[0]['price'], 5900000)
        self.assertIn('تن ماهی مکنزی', rows[0]['title'])
        self.assertIn('باکس ۲۴ عددی', rows[0]['title'])
        self.assertTrue(rows[0]['url'].startswith('https://emalls.ir/مشخصات_'))

    def test_empty_first_pass_retries_with_a_simplified_query(self):
        empty = Response(text='<div>هیچ موردی وجود ندارد</div>')
        calls = {'count': 0}

        class CountingSession(Session):
            def get(self, url, **kwargs):
                calls['count'] += 1
                if calls['count'] == 1:
                    return empty
                return Response(text=EmallsTests.HTML)

        session = CountingSession()
        rows = fetch_emalls('چای دوغزال ۵۰۰ گرمی', TEA, session=session,
                            sleep=self.clock.sleep, clock=self.clock)
        self.assertEqual(calls['count'], 2)
        self.assertEqual(len(rows), 1)


class FanOutTests(PacingTestCase):
    def test_one_source_failing_never_blocks_the_others(self):
        torob_rows = [{'title': 'تن ماهی مکنزی 180 گرم', 'url': 'https://torob.com/p/1/x/',
                       'merchant': '', 'price': 247000, 'currency': 'TMN', 'provider': 'torob'}]
        # The Step 3/5 keyed layer added four more fetchers (tavily_keyed,
        # serper, firecrawl, exa) to the fan-out; they must be stubbed too,
        # or they make live calls during the test and contribute quotes.
        with patch('catalog.market_sources.fetch_torob', return_value=torob_rows), \
                patch('catalog.market_sources.fetch_digikala',
                      side_effect=MarketSourceError('digikala down')), \
                patch('catalog.market_sources.fetch_tavily_keyless',
                      side_effect=MarketSourceRateLimited('tavily throttled')), \
                patch('catalog.market_sources.fetch_tavily_keyed', return_value=[]), \
                patch('catalog.market_sources.fetch_serper', return_value=[]), \
                patch('catalog.market_sources.fetch_firecrawl', return_value=[]), \
                patch('catalog.market_sources.fetch_exa', return_value=[]), \
                patch('catalog.market_sources.fetch_emalls', return_value=[]):
            outcome = search_market_sources_for_identity(
                TUNA, sleep=self.clock.sleep, clock=self.clock)
        self.assertTrue(outcome['found'])
        self.assertEqual(len(outcome['quotes']), 1)
        self.assertEqual(outcome['quotes'][0]['provider'], 'torob')
        self.assertIn('digikala', outcome['errors'])
        self.assertIn('tavily', outcome['errors'])

    def test_quotes_dedupe_by_url_cheapest_wins(self):
        rows = [
            {'title': 'تن ماهی مکنزی 180 گرم', 'url': 'https://shop.example/a',
             'merchant': '', 'price': 260000, 'currency': 'TMN', 'provider': 'torob'},
            {'title': 'تن ماهی مکنزی 180 گرم', 'url': 'https://shop.example/a',
             'merchant': '', 'price': 247000, 'currency': 'TMN', 'provider': 'digikala'},
        ]
        self.assertEqual(match_rows(rows, TUNA)[0]['price'], 247000)

    def test_wrong_variant_rows_never_become_quotes(self):
        rows = [{'title': 'کنسرو ماهی تن محفل 180 گرم', 'url': 'https://shop.example/a',
                 'merchant': '', 'price': 200000, 'currency': 'TMN', 'provider': 'torob'}]
        self.assertEqual(match_rows(rows, TUNA), [])

    def test_search_rejects_bad_input(self):
        with self.assertRaises(MarketSourceError):
            search_market_sources([])
        with self.assertRaises(MarketSourceError):
            search_market_sources([TUNA], batch_size=0)
        with self.assertRaises(MarketSourceError):
            search_market_sources_for_identity({}, sleep=self.clock.sleep,
                                               clock=self.clock)


class MarketSourcesRouteTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.path = str(Path(self.temp.name) / 'pipeline.sqlite')
        self.env = patch.dict(os.environ, {
            'PIPELINE_DB_PATH': self.path,
            'REFERENCE_OWNER_IDS': 'wp:7',
            'REFERENCE_BRIDGE_TOKEN': 'synthetic-bridge-token-0123456789',
            'MOLAVI_MARKET_SOURCES_STATE_PATH':
                str(Path(self.temp.name) / 'pacing.json'),
        })
        self.env.start()
        self.addCleanup(self.env.stop)
        reset_pacer_for_tests()
        self.headers = {'X-Molavi-Reference-Token': 'synthetic-bridge-token-0123456789',
                        'X-Molavi-Actor': 'wp:7'}

    def tearDown(self):
        reset_pacer_for_tests()

    def test_route_requires_owner_auth_and_valid_identities(self):
        import app as app_module
        client = app_module.app.test_client()
        self.assertEqual(client.post('/pipeline/market-sources',
                                     json={'identities': [TUNA]}).status_code, 401)
        self.assertEqual(client.post('/pipeline/market-sources', headers={
            **self.headers, 'X-Molavi-Actor': 'wp:8'},
            json={'identities': [TUNA]}).status_code, 403)
        self.assertEqual(client.post('/pipeline/market-sources', headers=self.headers,
                                     json={}).status_code, 400)
        self.assertEqual(client.post('/pipeline/market-sources', headers=self.headers,
                                     json={'identities': []}).status_code, 400)
        self.assertEqual(client.post('/pipeline/market-sources', headers=self.headers,
                                     json={'identities': [TUNA], 'extra': 1}).status_code, 400)

    def test_route_returns_per_product_quotes(self):
        import app as app_module
        quotes = [{'title': 'تن ماهی مکنزی 180 گرم', 'url': 'https://torob.com/p/1/x/',
                   'merchant': '', 'provider': 'torob', 'pack_count': 1,
                   'price': 247000, 'currency': 'TMN'}]
        fake = [{'product_index': 0, 'identity': TUNA, 'found': True,
                 'quotes': quotes, 'errors': {}}]
        with patch('catalog.market_sources.search_market_sources',
                   return_value=fake) as search:
            response = app_module.app.test_client().post(
                '/pipeline/market-sources', headers=self.headers,
                json={'identities': [TUNA]})
        self.assertEqual(response.status_code, 200)
        data = response.get_json()
        self.assertTrue(data['ok'])
        self.assertEqual(data['results'], fake)
        search.assert_called_once()
        self.assertEqual(search.call_args.args[0], [TUNA])


if __name__ == '__main__':
    unittest.main()
