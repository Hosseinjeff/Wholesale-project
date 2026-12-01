"""Regular-price Step 3 (2026-12-01): the host fan-out returns a regular
price where the source states one, and never invents one.

Run from the repo root: python3 -m unittest tests.test_market_sources_regular_price -v
"""
import unittest

from catalog.market_sources import (
    _digikala_product_rows,
    _firecrawl_row,
    _serper_row,
    _tavily_row,
    extract_snippet_price,
    extract_snippet_prices,
    match_rows,
    parse_emalls_html,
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


if __name__ == '__main__':
    unittest.main()
