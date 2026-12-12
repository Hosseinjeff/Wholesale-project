import hashlib
import os
import tempfile
import unittest
from unittest.mock import patch

from catalog.publish import publish_shop, site_products
from catalog.product_identity import product_row_id
from catalog.sync import MemoryStore


def _store() -> MemoryStore:
    store = MemoryStore()
    store.sheets["Products"] = [[
        "Product Name",
        "Sale Price",
        "Consumer Price",
        "Actual Price",
        "Channel Username",
        "Status",
        "Min Qty",
        "Image File ID",
        "Packaging",
        "Product ID",
        "Latest Offer ID",
        "Channel",
        "Batch ID",
        "Message Timestamp",
    ], [
        "آب سودا",
        "50000",
        "88000",
        "",
        "@bonakdarjavan",
        "imported",
        "6",
        "AgACAgQAAxkBAAIB",
        "۶ عددی",
        "stable-soda",
        "offer-soda",
        "telegram",
        "batch-soda",
        "1700000000",
    ], [
        "خراب",
        "1000",
        "",
        "",
        "@top_shop_rahimi",
        "needs_review",
        "",
        "",
        "",
        "stable-bad",
        "offer-bad",
        "telegram",
        "batch-bad",
        "1700000001",
    ], [
        "بدون قیمت",
        "",
        "",
        "",
        "@nobelshop118",
        "imported",
        "",
        "",
        "",
        "",
        "",
        "",
        "",
        "",
    ]]
    store.sheets["Offers"] = [["Offer ID", "Product Name", "Channel Username", "Channel", "Batch ID", "Message Timestamp"], [
        "offer-soda", "آب سودا", "@bonakdarjavan", "telegram", "batch-soda", "1700000000",
    ], [
        "offer-bad", "خراب", "@top_shop_rahimi", "telegram", "batch-bad", "1700000001",
    ]]
    store.sheets["Shop"] = [["Min Margin", "0.12"]]
    return store


class PublishTests(unittest.TestCase):
    def test_publish_keeps_message_pack_size_separate_from_order_minimum(self):
        cases = [
            (12, "۶ عددی", 12),  # Structured count from the bot is authoritative.
            (6, "", 6),          # A real pack count can equal the order minimum.
            ("", "تعداد داخل کارتون: ١٢", 12),
            ("", "بسته ۲۵ عدد و کارتن ۳۶ بسته", 36),
            ("", "قیمت کارتن: ۴۰۰ تومان", 0),
            (1000, "کارتن ۱۲ عددی", 12),
            ("", "", 0),
        ]
        for bot_count, packaging, expected in cases:
            with self.subTest(bot_count=bot_count, packaging=packaging):
                store = _store()
                products = store.sheets['Products']
                products[0].append('Package Count')
                products[1].append(bot_count)
                products[1][products[0].index('Packaging')] = packaging
                soda = next(item for item in site_products(store) if item['name'] == 'آب سودا')
                self.assertEqual(soda['min'], 6)
                self.assertEqual(soda['pack_size'], expected)
                self.assertEqual(soda['pack_size_source'], 'message' if expected else 'unknown')

    def test_site_products_split_sell_and_hold(self):
        products = site_products(_store())
        self.assertIsNotNone(products)
        assert products is not None
        by_name = {product["name"]: product for product in products}
        self.assertEqual(set(by_name), {"آب سودا", "خراب"})
        soda = by_name["آب سودا"]
        self.assertEqual(soda["status"], "sell")
        self.assertEqual(soda["sale"], 50000)
        self.assertEqual(soda["shelf"], 88000)
        self.assertEqual(soda["min"], 6)
        self.assertEqual(soda["supplier"], "بنکدار جوان")
        self.assertEqual(soda["image_file_id"], "AgACAgQAAxkBAAIB")
        self.assertEqual(
            soda["id"],
            hashlib.sha256("@bonakdarjavan|آب سودا".encode()).hexdigest()[:12],
        )
        self.assertEqual(by_name["خراب"]["status"], "hold")

    def test_volume_variants_publish_distinct_woo_skus(self):
        store = _store()
        products = store.sheets['Products']
        products[0].append('Volume')
        products[0].append('Variation Type')
        products[0].append('Package Count')
        products[1].extend(['250 میل', '', 24])
        products[2].extend(['', '', ''])
        second = list(products[1])
        second[products[0].index('Latest Offer ID')] = 'offer-soda-1.5l'
        second[products[0].index('Volume')] = '1.5 لیتر'
        identity = dict(zip(products[0], second))
        second[products[0].index('Product ID')] = product_row_id(identity)
        store.sheets['Products'].append(second)
        offer_headers = store.sheets['Offers'][0]
        store.sheets['Offers'].append([
            {'Offer ID':'offer-soda-1.5l','Product Name':'آب سودا',
             'Channel Username':'@bonakdarjavan','Channel':'telegram',
             'Batch ID':'batch-soda','Message Timestamp':'1700000000'}[header]
            for header in offer_headers
        ])

        variants = [item for item in site_products(store) if item['name'] == 'آب سودا']
        self.assertEqual(len(variants), 2)
        self.assertEqual(len({item['id'] for item in variants}), 2)

    def test_explicit_supplier_unavailability_is_carried_but_unknown_is_not_stock_proof(self):
        store = _store()
        store.sheets["Products"][0].append("Stock Status")
        store.sheets["Products"][1].append("Out of Stock")
        by_name = {item["name"]: item for item in site_products(store)}
        self.assertEqual(by_name["آب سودا"]["supplier_availability"], "outofstock")
        self.assertEqual(by_name["آب سودا"]["status"], "hold")
        self.assertEqual(by_name["خراب"]["supplier_availability"], "unknown")

    def test_fresh_unknown_stock_stays_listed_but_explicit_persian_sold_out_is_held(self):
        store = _store()
        store.sheets["Products"][0].append("Stock Status")
        store.sheets["Products"][1].append("")
        store.sheets["Products"][2].append("")
        first = next(item for item in site_products(store) if item["name"] == "آب سودا")
        self.assertEqual(first["status"], "sell")
        self.assertEqual(first["supplier_availability"], "unknown")
        store.sheets["Products"][1][-1] = "موجود نداریم"
        revised = next(item for item in site_products(store) if item["name"] == "آب سودا")
        self.assertEqual(revised["status"], "hold")
        self.assertEqual(revised["supplier_availability"], "outofstock")

    def test_invalid_product_cells_are_projected_as_holds_instead_of_leaving_old_woo_prices_live(self):
        store = MemoryStore()
        store.sheets['Products'] = [[
            'Product ID','Product Name','Channel Username','Sale Price','Consumer Price',
            'Status','Stock Status','Latest Offer ID','Message Timestamp',
        ], [
            'stable-row-1','Edited item','@bonakdarjavan',50000,'bad amount',
            'imported','Available','offer-1','2026-10-28T12:00:00+00:00',
        ], [
            'stable-row-2','','@bonakdarjavan',50000,80000,
            'imported','Available','offer-2','2026-10-28T12:00:00+00:00',
        ]]
        with tempfile.TemporaryDirectory() as directory, patch.dict(os.environ, {
                'PIPELINE_DB_PATH': os.path.join(directory, 'pipeline.sqlite')}):
            products = site_products(store)
        self.assertEqual({item['source_record_id']:item['status'] for item in products},
                         {'stable-row-1':'hold','stable-row-2':'hold'})
        self.assertEqual(next(item for item in products if item['source_record_id']=='stable-row-2')['name'],'')

    def test_missing_sheet_is_not_an_empty_catalog(self):
        self.assertIsNone(site_products(MemoryStore()))

    def test_product_with_missing_latest_offer_is_held(self):
        store=_store()
        store.sheets["Products"][1][store.sheets["Products"][0].index("Latest Offer ID")]='missing-offer'
        product=next(item for item in site_products(store) if item['name']=='آب سودا')
        self.assertEqual(product['status'],'hold')
        self.assertEqual(product['source_integrity_issues'],['offer_not_found'])

    def test_publish_skips_when_unconfigured(self):
        with patch.dict(os.environ, {"SHOP_SITE_URL": "", "SHOP_NOTIFY_SECRET": ""}, clear=False):
            result = publish_shop(_store())
        self.assertFalse(result["pushed"])
        self.assertEqual(result["reason"], "unconfigured")

    def test_publish_posts_catalog_then_drains_images(self):
        store = _store()
        calls = []

        class Response:
            def __init__(self, body):
                self.status_code = 200
                self._body = body

            def json(self):
                return self._body

        def post(url, json, headers, timeout):
            calls.append((url, json, headers, timeout))
            if json.get("mode") == "images":
                return Response({"ok": True, "attached": 1, "images_left": 0, "pending": []})
            return Response({
                "ok": True,
                "created": 1,
                "updated": 0,
                "hidden": 1,
                "attached": 0,
                "images_left": 1,
                "pending": [{"product": 9, "file": "AgACAgQAAxkBAAIB"}],
            })

        env = {"SHOP_SITE_URL": "https://shop.example", "SHOP_NOTIFY_SECRET": "secret"}
        photo = patch("catalog.publish._telegram_photo", return_value=(b"\xff\xd8\xff" + b"x" * 40, "image/jpeg"))
        with patch.dict(os.environ, env, clear=False), patch("catalog.publish.requests.post", side_effect=post), photo:
            result = publish_shop(store)
        self.assertTrue(result["pushed"])
        self.assertEqual(result["created"], 1)
        self.assertEqual(result["attached"], 1)
        self.assertEqual(result["images_left"], 0)
        self.assertEqual(calls[0][0], "https://shop.example/?molavi-sync=1")
        self.assertEqual(calls[0][2]["X-Shop-Token"], "secret")
        # The secret travels in the header only, never in a request body.
        for _url, body, _headers, _timeout in calls:
            self.assertNotIn("token", body)
        self.assertEqual(calls[0][1]["products"][0]["name"], "آب سودا")
        self.assertTrue(calls[0][1]["catalog_complete"])
        self.assertIn("settings", calls[0][1])
        self.assertEqual(calls[1][1]["mode"], "images")
        self.assertEqual(calls[1][1]["images"][0]["file"], "AgACAgQAAxkBAAIB")
        self.assertEqual(calls[1][1]["images"][0]["product"], 9)


if __name__ == "__main__":
    unittest.main()
