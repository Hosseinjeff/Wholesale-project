"""Regular-price Step 5 (2026-12-01): the verified new market sources.

Exa keyless MCP joins the host fan-out; Firecrawl scrape reads JS-shell
shop pages (bonakstar, buskool); buskool's consumer price is a regular
price; the six new shops are discovery targets (their listings arrive
under the search provider that found them). Digikala API stays the
Digikala source — the scrape probe showed its rendered page is too noisy
for the extractor, so scrape is never used for Digikala.

Fixtures are the real probe payloads from 2026-12-01 (tuna مکنزی 180g,
رب چین چین): the Exa text is verbatim from the live web_search_exa call,
the scrape markdowns are the price blocks of the live firecrawl_scrape
calls. No live calls are made here — _mcp_call is stubbed where a fetch
is exercised.

Run from the repo root: python3 -m unittest tests.test_market_sources_step5 -v
"""
import unittest

import catalog.market_sources as ms
from catalog.market_sources import (
    MARKET_SOURCE_FETCHERS,
    _exa_parse_blocks,
    _exa_row,
    _scrape_row,
    _scrape_unpriced_results,
    extract_scraped_prices,
    extract_snippet_prices,
    fetch_exa,
    match_rows,
)

IDENTITY = {'terms': ['تن', 'ماهی', 'مکنزی'],
            'sizes': {'weight': '180 گرم'}, 'pack_count': 1}
IDENTITY24 = {'terms': ['تن', 'ماهی', 'خوش', 'طعم'],
              'sizes': {'weight': '180 گرم'}, 'pack_count': 24}

# Verbatim Exa web_search_exa text, tuna query, 2026-12-01 (3 of 5 blocks).
EXA_TEXT = """Title: مکنزی تن ماهی ساده 180گ | بازار بزرگ مواد غذایی وکیل
URL: https://vakilco.com/product/22527/%D9%85%DA%A9%D9%86%D8%B2%DB%8C-%D8%AA%D9%86-%D9%85%D8%A7%D9%87%DB%8C-%D8%B3%D8%A7%D8%AF%D9%87-180%DA%AF
Published: N/A
Author: N/A
Highlights:
مکنزی تن ماهی ساده 180گ | بازار بزرگ مواد غذایی وکیل
 موجودی: 71 عدد 
 290,000تومان 4% 
279,000تومان
---
Title: کنسرو ماهی تن 180 گرمی مکنزی - فروشگاه های زنجیره ای افق کوروش
URL: https://shop.okcs.com/products/%DA%A9%D9%86%D8%B3%D8%B1%D9%88-%D9%85%D8%A7%D9%87%DB%8C-%D8%AA%D9%86-180-%DA%AF%D8%B1%D9%85%DB%8C-%D9%85%DA%A9%D9%86%D8%B2%DB%8C
Published: N/A
Author: N/A
Highlights:
کنسرو ماهی تن 180 گرمی مکنزی — قیمت بدون تخفیف: 299,000 تومان، قیمت با تخفیف: 260,130 تومان
---
Title: خرید و قیمت کنسرو ماهی تن در روغن گیاهی مکنزی وزن 180 گرم
URL: https://snappshop.ir/product/snp-1614314435
Published: N/A
Author: N/A
Highlights:
کنسرو ماهی تن در روغن گیاهی مکنزی وزن 180 گرم — 225,600 تومان
"""

# Price blocks of the live firecrawl_scrape markdowns, 2026-12-01.
BONAKSTAR_MD = """قیمت هر بستهٔ ۲۴ عددی

-۳۵٪ ~~قیمت قبل از تخفیف: ۶٬۹۶۰٬۰۰۰~~

۴٬۴۹۹٬۰۴۰تومان

هر عدد: ۱۸۷٬۴۶۰ تومان(مصرف‌کننده: ۲۹۰٬۰۰۰ تومان)

صرفه‌جویی هر بسته در عمده فروشی آنلاین بنک استار: ۲٬۴۶۰٬۹۶۰ تومان
"""
HYPERBAZAR_MD = """تخفیف -7,800 تومان

282,200 تومان بدون مالیات 290,000 تومان

(282,200 تومان عدد)
"""
BUSKOOL_MD = """229,800تومان

مصرف کننده 290.000

قیمت فعلی:229,800 تومان
"""
# Digikala rendered page: no rule fires (the probe read 834,210 for a
# 3,336,840 pack) — the extractor must fail closed, not guess.
DIGIKALA_NOISE_MD = """بلک فرایدی

۹٪ فروش رفته

نمودار قیمت

834,210 تومان

مقایسه کالا
"""


class ExaParseTest(unittest.TestCase):
    def test_three_blocks_parse(self):
        blocks = _exa_parse_blocks(EXA_TEXT)
        self.assertEqual(len(blocks), 3)
        self.assertEqual(blocks[0]['url'],
                         'https://vakilco.com/product/22527/%D9%85%DA%A9%D9%86%D8%B2%DB%8C-%D8%AA%D9%86-%D9%85%D8%A7%D9%87%DB%8C-%D8%B3%D8%A7%D8%AF%D9%87-180%DA%AF')
        self.assertIn('مکنزی', blocks[0]['title'])
        self.assertIn('290,000', blocks[0]['highlights'])

    def test_empty_and_garbage_parse_to_nothing(self):
        self.assertEqual(_exa_parse_blocks(''), [])
        self.assertEqual(_exa_parse_blocks(None), [])
        self.assertEqual(_exa_parse_blocks('no results here'), [])


class ExaRowTest(unittest.TestCase):
    def test_vakilco_row_is_sale_only(self):
        # The 290,000/279,000 pair is unlabelled — fail-closed, no regular.
        row = _exa_row(_exa_parse_blocks(EXA_TEXT)[0])
        self.assertEqual(row['price'], 290000)
        self.assertNotIn('regular_price', row)
        self.assertEqual(row['provider'], 'exa')
        self.assertEqual(row['verified'], 'snippet')

    def test_okcs_row_carries_the_labelled_regular(self):
        row = _exa_row(_exa_parse_blocks(EXA_TEXT)[1])
        self.assertEqual(row['price'], 260130)
        self.assertEqual(row['regular_price'], 299000)

    def test_snappshop_row(self):
        row = _exa_row(_exa_parse_blocks(EXA_TEXT)[2])
        self.assertEqual(row['price'], 225600)
        self.assertNotIn('regular_price', row)

    def test_no_url_or_no_price_is_no_row(self):
        self.assertIsNone(_exa_row({'title': 'x', 'url': '', 'highlights': 'قیمت: 100,000 تومان'}))
        self.assertIsNone(_exa_row({'title': 'x', 'url': 'https://a.example/1', 'highlights': 'no price here'}))
        self.assertIsNone(_exa_row({'title': 'x', 'url': 'http://a.example/1', 'highlights': 'قیمت: 100,000 تومان'}))


class ConsumerLabelsTest(unittest.TestCase):
    def test_buskool_snippet_yields_sale_and_regular(self):
        sale, regular = extract_snippet_prices(
            'تناژ 229,800 تومان، خرد 239,000 تومان، مصرف کننده 290,000 تومان')
        self.assertEqual((sale, regular), (239000, 290000))

    def test_gheymat_masraf_label_counts(self):
        sale, regular = extract_snippet_prices(
            'قیمت: 239,000 تومان، قیمت مصرف: 290,000 تومان')
        self.assertEqual((sale, regular), (239000, 290000))

    def test_consumer_label_alone_has_no_sale_and_no_regular(self):
        self.assertEqual(extract_snippet_prices('مصرف کننده: 290,000 تومان'),
                         (None, None))

    def test_unlabelled_pair_still_has_no_regular(self):
        # Step 3 regression: a bare second amount is never a regular.
        sale, regular = extract_snippet_prices(
            'مکنزی تن ماهی ساده 180گ — 290,000 تومان 4% 279,000 تومان')
        self.assertEqual(sale, 290000)
        self.assertIsNone(regular)


class ScrapeExtractorTest(unittest.TestCase):
    def test_bonakstar_strikethrough_pair(self):
        self.assertEqual(extract_scraped_prices(BONAKSTAR_MD), (4499040, 6960000))

    def test_hyperbazar_discount_pair(self):
        self.assertEqual(extract_scraped_prices(HYPERBAZAR_MD), (282200, 290000))

    def test_buskool_consumer_label(self):
        self.assertEqual(extract_scraped_prices(BUSKOOL_MD), (229800, 290000))

    def test_digikala_noise_fails_closed(self):
        # The live probe misread this shape (834,210 for a 3,336,840
        # pack) — no rule fires, so no price at all.
        self.assertEqual(extract_scraped_prices(DIGIKALA_NOISE_MD), (None, None))

    def test_empty_and_priceless_fail_closed(self):
        self.assertEqual(extract_scraped_prices(''), (None, None))
        self.assertEqual(extract_scraped_prices(None), (None, None))
        self.assertEqual(extract_scraped_prices('موجود نیست'), (None, None))

    def test_strikethrough_with_two_numbers_is_not_a_regular(self):
        self.assertEqual(extract_scraped_prices(
            '~~قیمت قبل از تخفیف: 290,000 و 300,000~~\n250,000 تومان'),
            (None, None))

    def test_regular_below_the_sale_is_not_a_pair(self):
        self.assertEqual(extract_scraped_prices(
            '~~قیمت قبل از تخفیف: 200,000~~\n250,000 تومان'),
            (None, None))

    def test_discount_pair_needs_the_exact_difference(self):
        # 290,000 - 282,200 = 7,800, not the stated 5,000: two unrelated
        # prices, not a sale/regular pair.
        self.assertEqual(extract_scraped_prices(
            'تخفیف -5,000 تومان\n282,200 تومان 290,000 تومان'),
            (None, None))


class ScrapeRowTest(unittest.TestCase):
    def test_bonakstar_row_carries_scraped_verification(self):
        row = _scrape_row('https://bonakstar.com/product/tuna-180-g-khoshtam',
                          'تن ماهی 180 گرم خوش طعم (24 عددی)', 'exa', BONAKSTAR_MD)
        self.assertEqual(row['price'], 4499040)
        self.assertEqual(row['regular_price'], 6960000)
        self.assertEqual(row['provider'], 'exa')
        self.assertEqual(row['verified'], 'scraped')
        # The price-block window travels as the snippet, so match_rows
        # can read the stated per-unit price from it.
        self.assertIn('هر عدد', row['snippet'])

    def test_no_price_is_no_row(self):
        self.assertIsNone(_scrape_row('https://bonakstar.com/p/1', 'x', 'exa',
                                      DIGIKALA_NOISE_MD))


class ScrapeFallbackTest(unittest.TestCase):
    def setUp(self):
        self._real_mcp = ms._mcp_call
        self._real_pacer = ms._pacer_wait
        ms._pacer_wait = lambda *args, **kwargs: None

    def tearDown(self):
        ms._mcp_call = self._real_mcp
        ms._pacer_wait = self._real_pacer

    def _scrape_result(self, markdown):
        import json as _json
        return {'content': [{'type': 'text',
                             'text': _json.dumps({'markdown': markdown},
                                                 ensure_ascii=False)}]}

    def test_unpriced_bonakstar_url_is_scraped(self):
        ms._mcp_call = lambda *args, **kwargs: self._scrape_result(BONAKSTAR_MD)
        rows = _scrape_unpriced_results(
            [('تن ماهی 180 گرم خوش طعم (24 عددی)',
              'https://bonakstar.com/product/tuna-180-g-khoshtam')],
            [], 'exa', session=None, sleep=lambda s: None, clock=lambda: 0.0)
        self.assertEqual(len(rows), 1)
        self.assertEqual(rows[0]['price'], 4499040)
        self.assertEqual(rows[0]['regular_price'], 6960000)
        self.assertEqual(rows[0]['verified'], 'scraped')
        self.assertEqual(rows[0]['provider'], 'exa')

    def test_non_scrape_hosts_are_never_scraped(self):
        calls = []
        ms._mcp_call = lambda *args, **kwargs: calls.append(args) or self._scrape_result(BONAKSTAR_MD)
        rows = _scrape_unpriced_results(
            [('تن ماهی مکنزی 180 گرم', 'https://shop.okcs.com/p/1'),
             ('تن ماهی مکنزی 180 گرم', 'https://torob.com/p/1')],
            [], 'exa', session=None, sleep=lambda s: None, clock=lambda: 0.0)
        self.assertEqual(rows, [])
        self.assertEqual(calls, [])

    def test_already_rowed_url_is_not_scraped_again(self):
        calls = []
        ms._mcp_call = lambda *args, **kwargs: calls.append(args) or self._scrape_result(BONAKSTAR_MD)
        rows = _scrape_unpriced_results(
            [('تن ماهی 180 گرم خوش طعم (24 عددی)',
              'https://bonakstar.com/product/tuna-180-g-khoshtam')],
            [{'url': 'https://bonakstar.com/product/tuna-180-g-khoshtam',
              'price': 4499040}],
            'exa', session=None, sleep=lambda s: None, clock=lambda: 0.0)
        self.assertEqual(rows, [])
        self.assertEqual(calls, [])

    def test_scrape_failure_is_no_row(self):
        def _fail(*args, **kwargs):
            raise ms.MarketSourceError('scrape failed')
        ms._mcp_call = _fail
        rows = _scrape_unpriced_results(
            [('تن ماهی 180 گرم خوش طعم (24 عددی)',
              'https://bonakstar.com/product/tuna-180-g-khoshtam')],
            [], 'exa', session=None, sleep=lambda s: None, clock=lambda: 0.0)
        self.assertEqual(rows, [])

    def test_at_most_two_scrapes_per_call(self):
        calls = []
        ms._mcp_call = lambda *args, **kwargs: calls.append(args) or self._scrape_result(BONAKSTAR_MD)
        candidates = [('t%d' % i, 'https://bonakstar.com/p/%d' % i) for i in range(4)]
        rows = _scrape_unpriced_results(
            candidates, [], 'exa', session=None, sleep=lambda s: None, clock=lambda: 0.0)
        self.assertEqual(len(calls), 2)
        self.assertEqual(len(rows), 2)


class FetchExaTest(unittest.TestCase):
    def setUp(self):
        self._real_mcp = ms._mcp_call
        self._real_pacer = ms._pacer_wait
        ms._pacer_wait = lambda *args, **kwargs: None

    def tearDown(self):
        ms._mcp_call = self._real_mcp
        ms._pacer_wait = self._real_pacer

    def test_fetch_exa_returns_rows(self):
        ms._mcp_call = lambda *args, **kwargs: {
            'content': [{'type': 'text', 'text': EXA_TEXT}]}
        rows = fetch_exa('تن ماهی مکنزی 180 گرم',
                         sleep=lambda s: None, clock=lambda: 0.0)
        self.assertEqual(len(rows), 3)
        self.assertEqual([row['provider'] for row in rows], ['exa'] * 3)
        self.assertEqual(rows[1]['regular_price'], 299000)

    def test_fetch_exa_empty_content_is_an_error(self):
        ms._mcp_call = lambda *args, **kwargs: {'content': []}
        with self.assertRaises(ms.MarketSourceError):
            fetch_exa('تن ماهی مکنزی 180 گرم',
                      sleep=lambda s: None, clock=lambda: 0.0)


class FanoutRegistrationTest(unittest.TestCase):
    def test_exa_is_a_registered_source(self):
        self.assertIn('exa', MARKET_SOURCE_FETCHERS)
        self.assertIs(MARKET_SOURCE_FETCHERS['exa'], fetch_exa)

    def test_search_one_source_dispatches_exa(self):
        real = ms.fetch_exa
        seen = {}
        ms.fetch_exa = lambda *args, **kwargs: seen.setdefault('called', True) or []
        try:
            ms._search_one_source('exa', IDENTITY, 'تن ماهی مکنزی 180 گرم',
                                  None, lambda s: None, lambda: 0.0)
        finally:
            ms.fetch_exa = real
        self.assertTrue(seen.get('called'))


class MatchRowsStep5Test(unittest.TestCase):
    def test_scrape_row_matches_with_stated_unit_basis(self):
        row = _scrape_row('https://bonakstar.com/product/tuna-180-g-khoshtam',
                          'تن ماهی 180 گرم خوش طعم (24 عددی)', 'exa', BONAKSTAR_MD)
        quotes = match_rows([row], IDENTITY24)
        self.assertEqual(len(quotes), 1)
        self.assertEqual(quotes[0]['price'], 4499040)
        self.assertEqual(quotes[0]['pack_count'], 24)
        # The window carries "هر عدد: ۱۸۷٬۴۶۰ تومان" — 187,460 x 24 is
        # the pack price, so the basis is confirmed, not divided.
        self.assertEqual(quotes[0]['price_basis'], 'stated_unit')
        self.assertEqual(quotes[0]['regular_price'], 6960000)

    def test_exa_okcs_row_matches_and_carries_its_regular(self):
        row = _exa_row(_exa_parse_blocks(EXA_TEXT)[1])
        quotes = match_rows([row], IDENTITY)
        self.assertEqual(len(quotes), 1)
        self.assertEqual(quotes[0]['price'], 260130)
        self.assertEqual(quotes[0]['regular_price'], 299000)


if __name__ == '__main__':
    unittest.main()
