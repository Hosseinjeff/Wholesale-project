"""Regular-price Step 3 (2026-12-01): the host fan-out returns a regular
price where the source states one, and never invents one.

Run from the repo root: python3 -m unittest tests.test_market_sources_regular_price -v
"""
import os
import tempfile
import unittest
from unittest.mock import patch

from catalog.market_sources import (
    MarketSourceRateLimited,
    _digikala_product_rows,
    _firecrawl_row,
    _serper_row,
    _tavily_row,
    enrich_quotes_regular_price,
    extract_snippet_price,
    extract_snippet_prices,
    find_stated_unit_prices,
    match_rows,
    parse_emalls_html,
    parse_pack_count,
    parse_stated_unit_price,
    parse_weight_grams,
    title_matches,
)

IDENTITY = {'terms': ['تن', 'ماهی', 'مکنزی'],
            'sizes': {'weight': '180 گرم'}, 'pack_count': 1}
OKCS = ('کنسرو ماهی تن 180 گرمی مکنزی — قیمت بدون تخفیف: 299,000 تومان، '
        'قیمت با تخفیف: 260,130 تومان')


class SnippetPricesTest(unittest.TestCase):
    def test_labelled_pair_returns_sale_and_regular(self):
        self.assertEqual(extract_snippet_prices(OKCS), (260130, 299000))
        # The sale price is the discounted amount, not the labelled one.
        self.assertEqual(extract_snippet_price(OKCS), 260130)

    def test_unlabelled_pair_has_no_regular(self):
        sale, regular = extract_snippet_prices(
            'مکنزی تن ماهی ساده 180گ — 290,000 تومان 4% 279,000 تومان')
        self.assertEqual(sale, 290000)
        self.assertIsNone(regular)

    def test_single_price_has_no_regular(self):
        self.assertEqual(extract_snippet_prices('قیمت: 247,000 تومان'),
                         (247000, None))

    def test_labelled_price_alone_has_no_sale_and_no_regular(self):
        self.assertEqual(
            extract_snippet_prices('قیمت بدون تخفیف: 299,000 تومان'),
            (None, None))

    def test_before_price_label_counts(self):
        self.assertEqual(
            extract_snippet_prices('قیمت: 290,000 تومان، قیمت قبل: 330,000 تومان'),
            (290000, 330000))

    def test_struck_through_label_after_the_amount_counts(self):
        self.assertEqual(
            extract_snippet_prices('330,000 تومان خط خورده، 290,000 تومان'),
            (290000, 330000))

    def test_inconsistent_pair_drops_the_regular(self):
        # Labelled "regular" below the sale price is not a regular price.
        sale, regular = extract_snippet_prices(
            'قیمت بدون تخفیف: 200,000 تومان، قیمت با تخفیف: 260,130 تومان')
        self.assertIsNone(regular)
        self.assertEqual(sale, 200000)

    def test_from_price_range_unchanged(self):
        self.assertEqual(extract_snippet_price('از 247,000 تومان الی 290,000 تومان'),
                         247000)


class DigikalaRowsTest(unittest.TestCase):
    def _product(self, selling, rrp=None):
        price = {'selling_price': selling}
        if rrp is not None:
            price['rrp_price'] = rrp
        return {'title_fa': 'تن ماهی مکنزی 180 گرم', 'id': 123,
                'default_variant': {'price': price,
                                    'seller': {'title': 'دیجی‌کالا'}}}

    def test_rrp_above_selling_becomes_regular_price(self):
        rows = _digikala_product_rows([self._product(60996000, 71760000)])
        self.assertEqual(rows[0]['price'], 6099600)
        self.assertEqual(rows[0]['regular_price'], 7176000)

    def test_rrp_equal_to_selling_carries_no_regular(self):
        rows = _digikala_product_rows([self._product(60996000, 60996000)])
        self.assertNotIn('regular_price', rows[0])

    def test_no_rrp_carries_no_regular(self):
        rows = _digikala_product_rows([self._product(60996000)])
        self.assertNotIn('regular_price', rows[0])


class SnippetRowsTest(unittest.TestCase):
    def test_tavily_row_carries_the_labelled_regular(self):
        row = _tavily_row({'title': 'تن ماهی مکنزی 180 گرم',
                           'url': 'https://shop.okcs.com/p/1',
                           'content': OKCS})
        self.assertEqual(row['price'], 260130)
        self.assertEqual(row['regular_price'], 299000)

    def test_serper_row_carries_the_labelled_regular(self):
        row = _serper_row({'title': 'تن ماهی مکنزی 180 گرم',
                           'link': 'https://shop.okcs.com/p/1',
                           'snippet': OKCS, 'displayedLink': 'shop.okcs.com'})
        self.assertEqual(row['price'], 260130)
        self.assertEqual(row['regular_price'], 299000)

    def test_firecrawl_row_carries_the_labelled_regular(self):
        row = _firecrawl_row({'title': 'تن ماهی مکنزی 180 گرم',
                              'url': 'https://shop.okcs.com/p/1',
                              'description': OKCS})
        self.assertEqual(row['price'], 260130)
        self.assertEqual(row['regular_price'], 299000)

    def test_unlabelled_snippet_row_has_no_regular_key(self):
        row = _tavily_row({'title': 'تن ماهی مکنزی 180 گرم',
                           'url': 'https://torob.com/p/1',
                           'content': 'قیمت: 247,000 تومان'})
        self.assertNotIn('regular_price', row)


class MatchRowsTest(unittest.TestCase):
    def test_regular_price_travels_with_its_row(self):
        quotes = match_rows(
            [{'title': 'تن ماهی مکنزی 180 گرم', 'url': 'https://a.example/1',
              'merchant': '', 'provider': 'digikala', 'price': 260130,
              'regular_price': 299000}], IDENTITY)
        self.assertEqual(quotes[0]['regular_price'], 299000)

    def test_cheapest_wins_keeps_the_winners_regular(self):
        quotes = match_rows(
            [{'title': 'تن ماهی مکنزی 180 گرم', 'url': 'https://a.example/1',
              'merchant': '', 'provider': 'digikala', 'price': 260130,
              'regular_price': 299000},
             {'title': 'تن ماهی مکنزی 180 گرم', 'url': 'https://a.example/1',
              'merchant': '', 'provider': 'digikala', 'price': 270000}],
            IDENTITY)
        self.assertEqual(len(quotes), 1)
        self.assertEqual(quotes[0]['price'], 260130)
        self.assertEqual(quotes[0]['regular_price'], 299000)

    def test_regular_below_the_sale_price_is_dropped(self):
        quotes = match_rows(
            [{'title': 'تن ماهی مکنزی 180 گرم', 'url': 'https://a.example/2',
              'merchant': '', 'provider': 'torob', 'price': 247000,
              'regular_price': 200000}], IDENTITY)
        self.assertNotIn('regular_price', quotes[0])

    def test_row_without_a_regular_has_no_regular_key(self):
        quotes = match_rows(
            [{'title': 'تن ماهی مکنزی 180 گرم', 'url': 'https://a.example/3',
              'merchant': '', 'provider': 'torob', 'price': 247000}], IDENTITY)
        self.assertNotIn('regular_price', quotes[0])

    def test_emalls_rows_carry_no_regular_price(self):
        html = ('<a class="prd-name" href="/p/1">تن ماهی مکنزی 180 گرم</a>'
                '<div class="prd-price">247,000</div>')
        rows = parse_emalls_html(html)
        self.assertEqual(len(rows), 1)
        self.assertNotIn('regular_price', rows[0])


# --- Step 4 (2026-12-01): carton-vs-unit basis + count disagreement -----
IDENTITY24 = {'terms': ['تن', 'ماهی', 'مکنزی'],
              'sizes': {'weight': '180 گرم'}, 'pack_count': 24}
CARTON_TITLE = 'تن ماهی مکنزی 180 گرم باکس 24 عددی'
STATED = 'قیمت هر عدد: 239,000 تومان'


class ParsePackCountTest(unittest.TestCase):
    def test_agreeing_repeats_read_one_count(self):
        self.assertEqual(parse_pack_count('باکس 24 عددی'), 24)
        self.assertEqual(parse_pack_count('بسته 24 عددی'), 24)

    def test_no_pack_stated_reads_one(self):
        self.assertEqual(parse_pack_count('تن ماهی مکنزی 180 گرم'), 1)

    def test_two_different_counts_fail_closed(self):
        self.assertIsNone(parse_pack_count('رب 800 گرم 24 عددی 12 تایی'))
        self.assertIsNone(parse_pack_count('بسته 24 عددی 12 عددی'))

    def test_a_consumer_price_marker_is_not_a_count(self):
        self.assertEqual(parse_pack_count('قند 700گ (138ف) 12ع'), 1)
        self.assertEqual(parse_pack_count('(138ف)'), 1)

    def test_n_pack_still_reads(self):
        self.assertEqual(parse_pack_count('tuna 12-pack'), 12)


class StatedUnitPriceTest(unittest.TestCase):
    def test_labelled_per_unit_amount(self):
        self.assertEqual(parse_stated_unit_price(STATED), 239000)
        self.assertEqual(parse_stated_unit_price('هر عدد 239000'), 239000)
        self.assertEqual(
            parse_stated_unit_price('قیمت واحد: 150,000 تومان'), 150000)

    def test_unlabelled_amount_is_not_stated(self):
        self.assertIsNone(parse_stated_unit_price('قیمت: 247,000 تومان'))

    def test_two_different_stated_amounts_are_ambiguous(self):
        self.assertIsNone(parse_stated_unit_price(
            'قیمت هر عدد: 239,000 تومان، قیمت هر عدد: 200,000 تومان'))
        self.assertEqual(find_stated_unit_prices(
            'قیمت هر عدد: 239,000 تومان، قیمت هر عدد: 200,000 تومان'),
            {239000, 200000})

    def test_rial_amount_converts_to_toman(self):
        self.assertEqual(
            parse_stated_unit_price('قیمت هر عدد: 2,390,000 ریال'), 239000)

    def test_fi_inside_another_word_does_not_match(self):
        # "کیفی" contains فی but is not a per-unit statement.
        self.assertIsNone(parse_stated_unit_price('کیفی 100000 تومان'))


class TitleMatchesBasisTest(unittest.TestCase):
    def test_disagreeing_counts_do_not_match(self):
        self.assertFalse(title_matches(
            'تن ماهی مکنزی 180 گرم 24 عددی 12 تایی', IDENTITY24))

    def test_a_consumer_price_number_is_not_a_weight(self):
        self.assertEqual(parse_weight_grams('قند 700 گرم (138ف) 12ع'), 700)


class MatchRowsBasisTest(unittest.TestCase):
    def _row(self, price, snippet='', regular=None, title=CARTON_TITLE):
        row = {'title': title, 'url': 'https://shop.example/tuna',
               'merchant': '', 'provider': 'tavily', 'price': price}
        if snippet:
            row['snippet'] = snippet
        if regular is not None:
            row['regular_price'] = regular
        return row

    def test_stated_unit_confirming_the_pack_price(self):
        quotes = match_rows([self._row(5736000, STATED, 6960000)], IDENTITY24)
        self.assertEqual(len(quotes), 1)
        self.assertEqual(quotes[0]['price'], 5736000)
        self.assertEqual(quotes[0]['pack_count'], 24)
        self.assertEqual(quotes[0]['price_basis'], 'stated_unit')
        self.assertEqual(quotes[0]['regular_price'], 6960000)

    def test_a_per_unit_listing_price_is_not_divided(self):
        # The listing price IS the stated per-unit price: the quote must
        # carry the pack-basis reconstruction, not a price WordPress
        # would divide by 24 (the 24x mis-pricing).
        quotes = match_rows([self._row(239000, STATED, 290000)], IDENTITY24)
        self.assertEqual(len(quotes), 1)
        self.assertEqual(quotes[0]['price'], 5736000)
        self.assertEqual(quotes[0]['pack_count'], 24)
        self.assertEqual(quotes[0]['price_basis'], 'stated_unit')
        # The regular comes from the same snippet, so it shares the
        # per-unit basis and scales with the price.
        self.assertEqual(quotes[0]['regular_price'], 6960000)

    def test_a_contradictory_stated_price_fails_closed(self):
        quotes = match_rows(
            [self._row(5736000, 'قیمت هر عدد: 100,000 تومان')], IDENTITY24)
        self.assertEqual(quotes, [])

    def test_ambiguous_stated_prices_fail_closed(self):
        quotes = match_rows([self._row(
            5736000, 'قیمت هر عدد: 239,000 تومان، قیمت هر عدد: 200,000 تومان')],
            IDENTITY24)
        self.assertEqual(quotes, [])

    def test_disagreeing_counts_fail_closed(self):
        quotes = match_rows([self._row(
            5736000, '', None, 'تن ماهی مکنزی 180 گرم 24 عددی 12 تایی')],
            IDENTITY24)
        self.assertEqual(quotes, [])

    def test_no_stated_price_still_divides_downstream(self):
        quotes = match_rows([self._row(5736000, '', 6960000)], IDENTITY24)
        self.assertEqual(len(quotes), 1)
        self.assertEqual(quotes[0]['price'], 5736000)
        self.assertEqual(quotes[0]['price_basis'], 'pack_divided')
        self.assertEqual(quotes[0]['regular_price'], 6960000)

    def test_an_out_of_bounds_scaled_regular_is_dropped(self):
        quotes = match_rows([self._row(239000, STATED, 5000000)], IDENTITY24)
        self.assertEqual(len(quotes), 1)
        self.assertEqual(quotes[0]['price'], 5736000)
        self.assertNotIn('regular_price', quotes[0])


class SnippetCarryTest(unittest.TestCase):
    def test_snippet_rows_carry_the_raw_text(self):
        self.assertEqual(_tavily_row(
            {'title': 'تن ماهی مکنزی 180 گرم', 'url': 'https://a.example/1',
             'content': OKCS})['snippet'], OKCS)
        self.assertEqual(_serper_row(
            {'title': 'تن ماهی مکنزی 180 گرم', 'link': 'https://a.example/1',
             'snippet': OKCS, 'displayedLink': 'a.example'})['snippet'], OKCS)
        self.assertEqual(_firecrawl_row(
            {'title': 'تن ماهی مکنزی 180 گرم', 'url': 'https://a.example/1',
             'description': OKCS})['snippet'], OKCS)


class PageReadEnrichmentTest(unittest.TestCase):
    """Daily price-check (2026-12-03): a Digikala/Torob listing re-read
    seconds later earns the quote its regular price. Nothing is invented:
    a moved price, a changed title, or a failed read leaves the quote
    without a regular price."""

    TOROB_URL = 'https://torob.com/p/11111111-2222-3333-4444-555555555555/x/'
    DIGIKALA_URL = 'https://www.digikala.com/product/dkp-12345678/'

    def _torob_quote(self, price=247000):
        return {'title': 'تن ماهی مکنزی 180 گرم', 'url': self.TOROB_URL,
                'merchant': '', 'provider': 'torob', 'pack_count': 1,
                'price': price, 'currency': 'TMN'}

    def _digikala_quote(self, price=300000):
        return {'title': 'تن ماهی مکنزی 180 گرم', 'url': self.DIGIKALA_URL,
                'merchant': 'digikala', 'provider': 'digikala', 'pack_count': 1,
                'price': price, 'currency': 'TMN'}

    def test_torob_confirmed_listing_earns_page_listing_regular(self):
        details = {'price': 247000, 'name': 'تن ماهی مکنزی 180 گرم',
                   'discount_old_price': None}
        with patch('catalog.market_sources.fetch_torob_details',
                   return_value=details):
            enriched, error = enrich_quotes_regular_price(
                [self._torob_quote()], IDENTITY, 'تن ماهی مکنزی')
        self.assertEqual(error, None)
        self.assertEqual(enriched, 1)

    def test_torob_confirmed_listing_sets_regular_and_page_verified(self):
        quote = self._torob_quote()
        details = {'price': 247000, 'name': 'تن ماهی مکنزی 180 گرم',
                   'discount_old_price': None}
        with patch('catalog.market_sources.fetch_torob_details',
                   return_value=details):
            enrich_quotes_regular_price([quote], IDENTITY, 'تن ماهی مکنزی')
        self.assertEqual(quote['regular_price'], 247000)
        self.assertEqual(quote['regular_price_basis'], 'page_listing')
        self.assertEqual(quote['verified'], 'page')

    def test_torob_moved_price_earns_nothing(self):
        quote = self._torob_quote()
        details = {'price': 250000, 'name': 'تن ماهی مکنزی 180 گرم',
                   'discount_old_price': None}
        with patch('catalog.market_sources.fetch_torob_details',
                   return_value=details):
            enriched, _ = enrich_quotes_regular_price(
                [quote], IDENTITY, 'تن ماهی مکنزی')
        self.assertEqual(enriched, 0)
        self.assertNotIn('regular_price', quote)

    def test_torob_stated_discount_beats_page_listing(self):
        quote = self._torob_quote()
        details = {'price': 247000, 'name': 'تن ماهی مکنزی 180 گرم',
                   'discount_old_price': 299000}
        with patch('catalog.market_sources.fetch_torob_details',
                   return_value=details):
            enrich_quotes_regular_price([quote], IDENTITY, 'تن ماهی مکنزی')
        self.assertEqual(quote['regular_price'], 299000)
        self.assertEqual(quote['regular_price_basis'], 'stated_discount')

    def test_digikala_reread_with_rrp_states_the_regular(self):
        quote = self._digikala_quote()
        row = {'title': 'تن ماهی مکنزی 180 گرم', 'url': self.DIGIKALA_URL,
               'merchant': 'digikala', 'price': 300000, 'currency': 'TMN',
               'provider': 'digikala', 'regular_price': 350000}
        with patch('catalog.market_sources.fetch_digikala',
                   return_value=[row]):
            enriched, _ = enrich_quotes_regular_price(
                [quote], IDENTITY, 'تن ماهی مکنزی')
        self.assertEqual(enriched, 1)
        self.assertEqual(quote['regular_price'], 350000)
        self.assertEqual(quote['regular_price_basis'], 'stated_rrp')

    def test_digikala_undiscounted_reread_earns_page_listing(self):
        quote = self._digikala_quote()
        row = {'title': 'تن ماهی مکنزی 180 گرم', 'url': self.DIGIKALA_URL,
               'merchant': 'digikala', 'price': 300000, 'currency': 'TMN',
               'provider': 'digikala'}
        with patch('catalog.market_sources.fetch_digikala',
                   return_value=[row]):
            enriched, _ = enrich_quotes_regular_price(
                [quote], IDENTITY, 'تن ماهی مکنزی')
        self.assertEqual(enriched, 1)
        self.assertEqual(quote['regular_price'], 300000)
        self.assertEqual(quote['regular_price_basis'], 'page_listing')
        self.assertEqual(quote['verified'], 'page')

    def test_digikala_page_read_failure_does_not_block_torob(self):
        # Promotion-gap fix (2026-12-05, Step-2 slice 1): a throttled
        # Digikala page read used to return early, so the Torob quote
        # for the same identity never earned its regular either. One
        # down source never blocks the others.
        torob_quote = self._torob_quote()
        digikala_quote = self._digikala_quote()
        details = {'price': 247000, 'name': 'تن ماهی مکنزی 180 گرم',
                   'discount_old_price': None}
        with patch('catalog.market_sources.fetch_digikala',
                   side_effect=MarketSourceRateLimited('digikala throttled')), \
             patch('catalog.market_sources.fetch_torob_details',
                   return_value=details):
            enriched, error = enrich_quotes_regular_price(
                [torob_quote, digikala_quote], IDENTITY, 'تن ماهی مکنزی')
        self.assertEqual(enriched, 1)
        self.assertEqual(torob_quote['regular_price'], 247000)
        self.assertEqual(torob_quote['regular_price_basis'], 'page_listing')
        self.assertEqual(torob_quote['verified'], 'page')
        self.assertNotIn('regular_price', digikala_quote)
        self.assertIn('digikala page read rate_limited', error or '')

    def test_torob_page_read_failure_still_reports_the_error(self):
        torob_quote = self._torob_quote()
        with patch('catalog.market_sources.fetch_torob_details',
                   side_effect=MarketSourceRateLimited('torob throttled')):
            enriched, error = enrich_quotes_regular_price(
                [torob_quote], IDENTITY, 'تن ماهی مکنزی')
        self.assertEqual(enriched, 0)
        self.assertNotIn('regular_price', torob_quote)
        self.assertIn('torob page read rate_limited', error or '')


class KeyedDailyCapTest(unittest.TestCase):
    """Daily price-check (2026-12-03): keyed Serper/Tavily searches stop
    at the daily credit budget instead of spending on duplicate batches."""

    def setUp(self):
        import catalog.market_sources as ms
        self.ms = ms
        # Isolate from the live pacing file: today's real verification
        # runs already recorded keyed spend there, which would leak into
        # the cap counts through _pacer_load.
        self.temp = tempfile.TemporaryDirectory()
        ms._KEYED_SPEND.clear()
        self._file_patch = patch.object(
            ms, '_pacer_file_path',
            return_value=os.path.join(self.temp.name, 'pacing.json'))
        self._file_patch.start()
        self._day_patch = patch.object(
            ms, '_keyed_pacific_day', return_value='2099-01-01')
        self._day_patch.start()

    def tearDown(self):
        self._day_patch.stop()
        self._file_patch.stop()
        self.ms._KEYED_SPEND.clear()
        self.temp.cleanup()

    def test_spend_under_the_cap_passes(self):
        self.ms._keyed_spend_record('serper')
        self.ms._keyed_spend_check('serper')  # No raise.

    def test_spend_at_the_cap_raises_rate_limited(self):
        with patch.object(self.ms, 'MARKET_SOURCE_KEYED_DAILY_CAP', 2):
            self.ms._keyed_spend_record('tavily_keyed')
            self.ms._keyed_spend_record('tavily_keyed')
            with self.assertRaises(MarketSourceRateLimited):
                self.ms._keyed_spend_check('tavily_keyed')

    def test_cap_is_per_provider(self):
        with patch.object(self.ms, 'MARKET_SOURCE_KEYED_DAILY_CAP', 1):
            self.ms._keyed_spend_record('serper')
            self.ms._keyed_spend_check('tavily_keyed')  # No raise.


if __name__ == '__main__':
    unittest.main()
