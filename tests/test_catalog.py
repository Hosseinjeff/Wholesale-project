import os
import unittest
from unittest.mock import patch

from catalog.extract import OFFER_HEADERS, PRODUCT_HEADERS, extract_products, extract_volume, extract_weight
from catalog.sync import (
    GoogleSheetStore,
    MemoryStore,
    SheetsRest,
    _product_id,
    _append_at_next_row,
    _verify_offer_ids_written,
    import_product_data,
    extend_header_row,
    finalize_batch,
    grid_expansion_requests,
    load_service_account_info,
    parse_prompt_answer,
    refresh_buying_desk,
    release_idle_memory,
    resolve_prompt,
)
from catalog.stock import explicit_stock_status, normalize_stock_status


BONAKDAR = (
    "کنسرو ماهی ۱۸۰ گرمی تاپ\n"
    "✅\n"
    "قیمت هر باکس: ۱,۲۵۰,۰۰۰ تومان\n"
    "دونه ای: ۵۲,۰۰۰ تومان\n"
    "قیمت مصرف: ۶۵,۰۰۰ تومان\n"
    "تعداد در باکس: ۲۴ عددی\n"
    "موجود ✅"
)

TOP_SHOP = (
    "انرژی زا هایپ اصلی\n"
    "✅در باکس ۲۴عددی\n"
    "✅قیمت هر باکس: ۱,۲۰۰,۰۰۰ تومان\n"
    "✅قیمت مصرف: ۶۵,۰۰۰ تومان"
)

NOBEL = "کاپوچینو گوددی ۳۰ تایی\n: ۷۵/۰۰۰\n\nهات چاکلت ۲۰ تایی\n: ۶۵/۰۰۰"
BONAKDAR_REPRICE = BONAKDAR.replace("۵۲,۰۰۰", "۶۰,۰۰۰").replace("۶۵,۰۰۰", "۷۰,۰۰۰")


class ExtractTests(unittest.TestCase):
    def test_product_ids_are_stable_unique_and_persian_safe(self):
        first=_product_id('نودل لیوانی شف هو،۱۲ عددی فلفلی','@bonakdarjavan')
        same=_product_id('نودل لیوانی شف هو،۱۲ عددی فلفلی','@bonakdarjavan')
        other_product=_product_id('نودل لیوانی شف هو،۱۲ عددی سبزیجات','@bonakdarjavan')
        other_supplier=_product_id('نودل لیوانی شف هو،۱۲ عددی فلفلی','@another-supplier')
        self.assertEqual(first,same)
        self.assertRegex(first,r'^p_[a-f0-9]{24}$')
        self.assertNotEqual(first,other_product)
        self.assertNotEqual(first,other_supplier)

    def test_stock_status_requires_clear_source_wording(self):
        self.assertEqual(explicit_stock_status('موجود نیست'), 'Out of Stock')
        self.assertEqual(explicit_stock_status('اتمام موجودی'), 'Out of Stock')
        self.assertEqual(explicit_stock_status('چای نمونه\nتمام شد'), 'Out of Stock')
        self.assertEqual(explicit_stock_status('موجود ✅'), 'Available')
        self.assertEqual(explicit_stock_status('قیمت تمام محصولات تغییر کرد'), 'Unknown')
        self.assertEqual(explicit_stock_status('ناموجود نیست'), 'Unknown')
        self.assertEqual(normalize_stock_status('در حال حاضر موجود نداریم'), 'Out of Stock')

    def test_universal_extraction_does_not_invent_stock_or_misread_status_as_title(self):
        current = extract_products('چای نمونه\nقیمت واحد: ۱۲٬۰۰۰ تومان', '@unknown')[0]
        self.assertEqual(current['stock_status'], 'Unknown')
        unavailable = extract_products('چای نمونه\nقیمت واحد: ۱۲٬۰۰۰ تومان\nموجود نیست', '@unknown')[0]
        self.assertEqual(unavailable['stock_status'], 'Out of Stock')

    def test_volume_and_weight_parsing_are_distinct_and_support_shorthand(self):
        self.assertEqual(extract_weight('آبلیمو مجید کوچک180گ(138ف)20ع***'), '180 گرم')
        self.assertEqual(extract_volume('آبلیمو دست چین1/2ل (304ف)6ع***'), '1.2 لیتر')
        self.assertEqual(extract_volume('محصول 180 گرم'), '')

    def test_regex_supplier_path_keeps_name_and_saves_title_weight(self):
        products = extract_products('آبلیمو مجید کوچک180گ(138ف)20ع***\nقیمت: ۴۰٬۰۰۰ تومان', '@other')
        self.assertEqual(len(products), 1)
        self.assertEqual(products[0]['name'], 'آبلیمو مجید کوچک180گ(138ف)20ع***')
        self.assertEqual(products[0]['weight'], '180 گرم')

    def test_bonakdar_uses_unit_price_and_consumer_price(self):
        products = extract_products(BONAKDAR, "@bonakdarjavan")
        self.assertEqual(len(products), 1)
        product = products[0]
        self.assertEqual(product["name"], "کنسرو ماهی ۱۸۰ گرمی تاپ")
        self.assertEqual(product["sale_price"], 52000)
        self.assertEqual(product["price"], 52000)
        self.assertEqual(product["consumer_price"], 65000)
        self.assertEqual(product["package_price"], 1250000)
        self.assertEqual(product["price_type"], "unit")
        self.assertIn("۲۴ عددی", product["packaging"])

    def test_top_shop_keeps_consumer_price_and_ignores_box_price(self):
        products = extract_products(TOP_SHOP, "@top_shop_rahimi")
        self.assertEqual(len(products), 1)
        product = products[0]
        self.assertEqual(product["name"], "انرژی زا هایپ اصلی")
        self.assertEqual(product["sale_price"], 0)
        self.assertEqual(product["price"], 65000)
        self.assertEqual(product["consumer_price"], 65000)
        self.assertEqual(product["package_price"], 1200000)
        self.assertIn("24", product["packaging"])

    def test_nobelshop_keeps_the_first_priced_product(self):
        products = extract_products(NOBEL, "@nobelshop118")
        self.assertEqual(len(products), 1)
        product = products[0]
        self.assertEqual(product["name"], "کاپوچینو گوددی 30 تایی")
        self.assertEqual(product["price"], 75000)

    def test_unknown_channel_uses_the_universal_parser(self):
        content = "Test Product\nPrice: 125000 toman"
        products = extract_products(content, "@other")
        self.assertEqual(len(products), 1)
        self.assertEqual(products[0]["name"], "Test Product")
        self.assertEqual(products[0]["price"], 125000)
        self.assertEqual(products[0]["currency"], "IRT")

    def test_bonakdar_keeps_the_name_and_the_carton_count(self):
        croissant = (
            "کروسان پچ‌ پچ ،کارتن ۳۶ عددی\n"
            "قیمت فروش ما : ۳۰/۰۰۰ تومان\n"
            "قیمت مصرف کننده : ۵۰/۰۰۰ تومان"
        )
        tuna = (
            "تن ۱۸۰ گرم درب شفاف شیان،۲۴عدد\n"
            "قیمت فروش ما: ۲۵۵/۰۰۰ تومان\n"
            "قیمت مصرف کننده: ۳۴۵/۰۰۰ تومان"
        )
        cookie = (
            "کلوچه دوقلو تبرک،۳۰ عددی\n"
            "قیمت فروش ما: ۲۰/۰۰۰ تومان\n"
            "قیمت مصرف کننده: ندارد\n"
            "قیمت بالای ۵۰ کارتن ۱۹/۰۰۰ تومان"
        )
        pasta = (
            "پاستا فوری شف هو،۶ عددی\n"
            "طعم: آلفردو،پستو،گوجه ریحان،کاربونارا\n"
            "قیمت فروش ما: ۱۵۰/۰۰۰ تومان\n"
            "قیمت مصرف کننده: ۱۹۵/۰۰۰ تومان"
        )
        tea = (
            "چای کیسه ای لفاف دار شهرزاد\n"
            "بسته ۲۵ عدد و کارتن ۲۴ بسته\n"
            "قیمت فروش ما: ۱۱۵/۰۰۰ تومان\n"
            "قیمت مصرف کننده: ۲۰۰/۰۰۰ تومان"
        )
        sugar = (
            "قند شکسته درجه یک،۵ کیلویی\n"
            "قیمت فروش کیلو: ۱۲۶/۰۰۰ تومان"
        )

        products = extract_products(croissant, "@bonakdarjavan")
        self.assertEqual(products[0]["name"], "کروسان پچ‌ پچ")
        self.assertEqual(products[0]["packaging"], "کارتن ۳۶ عددی")
        self.assertEqual(products[0]["sale_price"], 30000)
        self.assertEqual(products[0]["price_type"], "unit")

        products = extract_products(tuna, "@bonakdarjavan")
        self.assertEqual(products[0]["name"], "تن ۱۸۰ گرم درب شفاف شیان")
        self.assertEqual(products[0]["packaging"], "۲۴عدد")
        self.assertEqual(products[0]["volume"], "")
        self.assertEqual(products[0]["weight"], "180 گرم")
        self.assertEqual(products[0]["sale_price"], 255000)
        self.assertEqual(products[0]["consumer_price"], 345000)

        products = extract_products(cookie, "@bonakdarjavan")
        self.assertEqual(products[0]["name"], "کلوچه دوقلو تبرک")
        self.assertEqual(products[0]["packaging"], "۳۰ عددی")
        self.assertEqual(products[0]["sale_price"], 20000)
        self.assertEqual(products[0]["package_price"], 0)

        products = extract_products(pasta, "@bonakdarjavan")
        self.assertEqual(products[0]["variation_type"], "آلفردو،پستو،گوجه ریحان،کاربونارا")
        self.assertEqual(products[0]["sale_price"], 150000)

        products = extract_products(tea, "@bonakdarjavan")
        self.assertEqual(products[0]["name"], "چای کیسه ای لفاف دار شهرزاد")
        self.assertEqual(products[0]["packaging"], "بسته ۲۵ عدد و کارتن ۲۴ بسته")

        products = extract_products(sugar, "@bonakdarjavan")
        self.assertEqual(products[0]["name"], "قند شکسته درجه یک،۵ کیلویی")
        self.assertEqual(products[0]["volume"], "")
        self.assertEqual(products[0]["weight"], "5 کیلوگرم")
        self.assertEqual(products[0]["sale_price"], 126000)
        self.assertEqual(products[0]["packaging"], "")


class FailingProductStore(MemoryStore):
    def append(self, name, rows):
        if name == "Products":
            raise RuntimeError("denied")
        super().append(name, rows)


class FailProductUpdates(MemoryStore):
    def __init__(self, times):
        super().__init__()
        self.remaining = times

    def write_rows(self, name, start_row, rows, value_input="RAW"):
        if name == "Products" and start_row > 1 and self.remaining:
            self.remaining -= 1
            raise RuntimeError("denied")
        super().write_rows(name, start_row, rows, value_input)


class FailFirstProductUpdate(FailProductUpdates):
    def __init__(self):
        super().__init__(1)


class SyncTests(unittest.TestCase):
    def setUp(self):
        extractor = patch("catalog.sync._extract_supplier_products", side_effect=extract_products)
        extractor.start()
        self.addCleanup(extractor.stop)

    def test_batch_writes_message_product_and_status(self):
        store = MemoryStore()
        result = finalize_batch(store, {
            "batch_id": "batch-1",
            "expected_count": 1,
            "messages": [{
                "id": "m1",
                "channel": "telegram",
                "channel_username": "@bonakdarjavan",
                "author": "shop",
                "content": BONAKDAR,
                "timestamp": "2026-11-04T10:00:00Z",
                "source_created_at": "2026-10-01T10:00:00Z",
                "source_update_at": "2026-11-04T10:00:00Z",
            }],
        })
        self.assertEqual(result["status"], "success")
        self.assertEqual(result["ack"], "ingestion_complete")
        self.assertEqual(result["processed_messages"], 1)
        self.assertFalse(result["rollback"])

        messages = store.read("MessageData")
        self.assertEqual(messages[1][messages[0].index("ID")], "m1")
        self.assertEqual(messages[1][messages[0].index("Status")], "product_listing")
        self.assertEqual(messages[1][messages[0].index("Source Post Created At")], "2026-10-01T10:00:00Z")
        self.assertEqual(messages[1][messages[0].index("Source Post Updated At")], "2026-11-04T10:00:00Z")

        products = store.read("Products")
        self.assertEqual(len(products), 2)
        self.assertEqual(products[1][products[0].index("Product Name")], "کنسرو ماهی ۱۸۰ گرمی تاپ")
        self.assertEqual(products[1][products[0].index("Sale Price")], 52000)
        self.assertEqual(products[1][products[0].index("Double Pack Price")], 1250000)
        self.assertEqual(products[1][products[0].index("Channel Username")], "@bonakdarjavan")

        status = store.read("BatchStatus")
        self.assertEqual(status[1][status[0].index("Batch ID")], "batch-1")
        self.assertEqual(status[1][status[0].index("Extraction Status")], "success")

        offers = store.read("Offers")
        self.assertEqual(len(offers), 2)
        self.assertEqual(offers[1][offers[0].index("Offer ID")], "batch-1:m1:0")
        self.assertEqual(offers[1][offers[0].index("Sale Price")], 52000)
        self.assertEqual(offers[1][offers[0].index("Source Post Created At")], "2026-10-01T10:00:00Z")
        self.assertEqual(offers[1][offers[0].index("Source Post Updated At")], "2026-11-04T10:00:00Z")
        self.assertEqual(products[1][products[0].index("Offer Count")], 1)
        self.assertEqual(products[1][products[0].index("Previous Sale Price")], "")
        self.assertEqual(products[1][products[0].index("Latest Offer ID")], "batch-1:m1:0")

    def test_repeat_product_updates_the_existing_row(self):
        store = MemoryStore()
        message = {
            "id": "m1",
            "channel": "telegram",
            "channel_username": "@nobelshop118",
            "content": NOBEL,
        }
        finalize_batch(store, {"batch_id": "b1", "messages": [message]})
        message["id"] = "m2"
        finalize_batch(store, {"batch_id": "b2", "messages": [message]})
        products = store.read("Products")
        self.assertEqual(len(products), 2)
        self.assertEqual(len(store.read("MessageData")), 3)
        self.assertEqual(len(store.read("Offers")), 3)
        self.assertEqual(products[1][products[0].index("Offer Count")], 2)
        self.assertEqual(products[1][products[0].index("Previous Sale Price")], "")
        self.assertEqual(products[1][products[0].index("Latest Offer ID")], "b2:m2:0")

    def test_repost_updates_the_row_that_kept_the_carton_in_the_name(self):
        store = MemoryStore()
        store.ensure("Products", PRODUCT_HEADERS)
        store.ensure("Offers", OFFER_HEADERS)
        product_headers = store.read("Products")[0]
        old = [""] * len(product_headers)
        old[product_headers.index("Product Name")] = "تن ۱۸۰ گرم درب شفاف شیان،۲۴عدد"
        old[product_headers.index("Channel Username")] = "@bonakdarjavan"
        old[product_headers.index("Sale Price")] = 240000
        old[product_headers.index("Consumer Price")] = 345000
        store.append("Products", [old])
        offer_headers = store.read("Offers")[0]
        offer = [""] * len(offer_headers)
        offer[offer_headers.index("Offer ID")] = "old:1"
        offer[offer_headers.index("Product Name")] = "تن ۱۸۰ گرم درب شفاف شیان،۲۴عدد"
        offer[offer_headers.index("Channel Username")] = "@bonakdarjavan"
        offer[offer_headers.index("Sale Price")] = 240000
        offer[offer_headers.index("Consumer Price")] = 345000
        store.append("Offers", [offer])
        finalize_batch(store, {
            "batch_id": "b",
            "messages": [{
                "id": "m1",
                "channel": "telegram",
                "channel_username": "@bonakdarjavan",
                "content": (
                    "تن ۱۸۰ گرم درب شفاف شیان،۲۴عدد\n"
                    "قیمت فروش ما: ۲۵۵/۰۰۰ تومان\n"
                    "قیمت مصرف کننده: ۳۴۵/۰۰۰ تومان"
                ),
            }],
        })
        products = store.read("Products")
        self.assertEqual(len(products), 2)
        self.assertEqual(products[1][products[0].index("Product Name")], "تن ۱۸۰ گرم درب شفاف شیان")
        self.assertEqual(products[1][products[0].index("Packaging")], "۲۴عدد")
        self.assertEqual(products[1][products[0].index("Sale Price")], 255000)
        self.assertEqual(products[1][products[0].index("Previous Sale Price")], 240000)
        self.assertEqual(products[1][products[0].index("Offer Count")], 2)

    def test_count_mismatch_does_not_extract(self):
        store = MemoryStore()
        result = finalize_batch(store, {
            "batch_id": "b",
            "expected_count": 2,
            "messages": [{
                "id": "m1",
                "channel": "telegram",
                "channel_username": "@bonakdarjavan",
                "content": BONAKDAR,
            }],
        })
        self.assertEqual(result["status"], "error")
        self.assertEqual(result["ack"], "ingestion_incomplete")
        self.assertNotIn("Products", store.sheets)
        self.assertNotIn("Offers", store.sheets)

    def test_product_write_failure_rolls_back(self):
        store = FailingProductStore()
        result = finalize_batch(store, {
            "batch_id": "b",
            "messages": [{
                "id": "m1",
                "channel": "telegram",
                "channel_username": "@bonakdarjavan",
                "content": BONAKDAR,
            }],
        })
        self.assertEqual(result["status"], "success")
        self.assertTrue(result["rollback"])
        self.assertEqual(result["processed_messages"], 0)
        self.assertEqual(len(store.read("MessageData")), 2)
        self.assertEqual(len(store.read("Offers")), 1)
        self.assertEqual(len(store.read("Products")), 1)

    def test_full_sheet_grows_before_the_next_write(self):
        requests = grid_expansion_requests(7, 757, 47, 761, 47)
        self.assertEqual(requests, [{
            "appendDimension": {
                "sheetId": 7,
                "dimension": "ROWS",
                "length": 4,
            }
        }])

    def test_grid_growth_is_skipped_when_the_sheet_already_fits(self):
        self.assertEqual(grid_expansion_requests(7, 800, 47, 761, 47), [])

    def test_new_price_keeps_the_previous_offer(self):
        store = MemoryStore()
        finalize_batch(store, {"batch_id": "b1", "messages": [{
            "id": "m1",
            "channel": "telegram",
            "channel_username": "@bonakdarjavan",
            "content": BONAKDAR,
        }]})
        finalize_batch(store, {"batch_id": "b2", "messages": [{
            "id": "m2",
            "channel": "telegram",
            "channel_username": "@bonakdarjavan",
            "content": BONAKDAR_REPRICE,
        }]})

        products = store.read("Products")
        offers = store.read("Offers")
        self.assertEqual(len(products), 2)
        self.assertEqual(len(offers), 3)
        row = products[1]
        headers = products[0]
        self.assertEqual(row[headers.index("Sale Price")], 60000)
        self.assertEqual(row[headers.index("Consumer Price")], 70000)
        self.assertEqual(row[headers.index("Previous Sale Price")], 52000)
        self.assertEqual(row[headers.index("Previous Consumer Price")], 65000)
        self.assertEqual(row[headers.index("Offer Count")], 2)
        self.assertEqual(row[headers.index("Latest Offer ID")], "b2:m2:0")
        self.assertEqual(row[headers.index("Price Changed At")], offers[2][offers[0].index("Import Timestamp")])
        self.assertEqual(offers[1][offers[0].index("Sale Price")], 52000)
        self.assertEqual(offers[2][offers[0].index("Sale Price")], 60000)

    def test_same_name_from_another_supplier_stays_separate(self):
        store = MemoryStore()
        content = "Test Product\nPrice: 125000 toman"
        finalize_batch(store, {"batch_id": "b1", "messages": [{
            "id": "m1",
            "channel": "telegram",
            "channel_username": "@one",
            "content": content,
        }]})
        finalize_batch(store, {"batch_id": "b2", "messages": [{
            "id": "m2",
            "channel": "telegram",
            "channel_username": "@two",
            "content": "Test Product\nPrice: 90000 toman",
        }]})
        products = store.read("Products")
        self.assertEqual(len(products), 3)
        self.assertEqual(len(store.read("Offers")), 3)

    def test_existing_sheet_price_becomes_the_previous_price(self):
        store = MemoryStore()
        store.sheets["Products"] = [[
            "Product Name",
            "Channel Username",
            "Sale Price",
            "Consumer Price",
            "Product ID",
            "Import Timestamp",
            "Last Updated",
            "Buyer Note",
            "Weight",
            "Packaging",
        ], [
            "کنسرو ماهی ۱۸۰ گرمی تاپ",
            "@bonakdarjavan",
            40000,
            50000,
            "keep-me",
            "2020-01-01T00:00:00.000Z",
            "2020-06-01T00:00:00.000Z",
            "call supplier",
            "180 گرم",
            "تعداد در باکس: ۲۴ عددی",
        ]]
        finalize_batch(store, {"batch_id": "b1", "messages": [{
            "id": "m1",
            "channel": "telegram",
            "channel_username": "@bonakdarjavan",
            "content": BONAKDAR,
        }]})
        finalize_batch(store, {"batch_id": "b2", "messages": [{
            "id": "m2",
            "channel": "telegram",
            "channel_username": "@bonakdarjavan",
            "content": BONAKDAR,
        }]})

        products = store.read("Products")
        offers = store.read("Offers")
        headers = products[0]
        row = products[1]
        self.assertEqual(len(products), 2)
        self.assertIn("Previous Sale Price", headers)
        self.assertEqual(headers[0], "Product Name")
        self.assertEqual(row[headers.index("Product ID")], "keep-me")
        self.assertEqual(row[headers.index("Import Timestamp")], "2020-01-01T00:00:00.000Z")
        self.assertEqual(row[headers.index("Sale Price")], 52000)
        self.assertEqual(row[headers.index("Previous Sale Price")], 40000)
        self.assertEqual(row[headers.index("Previous Consumer Price")], 50000)
        self.assertEqual(offers[1][offers[0].index("Batch ID")], "sheet")
        self.assertEqual(offers[1][offers[0].index("Sale Price")], 40000)
        self.assertEqual(offers[1][offers[0].index("Import Timestamp")], "2020-06-01T00:00:00.000Z")
        self.assertEqual(row[headers.index("Price Changed At")], offers[2][offers[0].index("Import Timestamp")])
        self.assertEqual(row[headers.index("Buyer Note")], "call supplier")
        self.assertEqual(row[headers.index("Offer Count")], 3)

    def test_header_extension_appends_missing_catalog_columns(self):
        extended, changed = extend_header_row(["Product Name", "Buyer Note"], PRODUCT_HEADERS)
        self.assertTrue(changed)
        self.assertEqual(extended[0], "Product Name")
        self.assertEqual(extended[1], "Buyer Note")
        self.assertIn("Previous Sale Price", extended)

        store = MemoryStore()
        store.ensure("Products", ["Product Name"])
        store.ensure("Products", PRODUCT_HEADERS)
        self.assertEqual(store.read("Products")[0][0], "Product Name")
        self.assertIn("Offer Count", store.read("Products")[0])

    def test_failed_update_retries_without_a_duplicate_offer(self):
        store = FailFirstProductUpdate()
        finalize_batch(store, {"batch_id": "b1", "messages": [{
            "id": "m1",
            "channel": "telegram",
            "channel_username": "@bonakdarjavan",
            "content": BONAKDAR,
        }]})
        result = finalize_batch(store, {"batch_id": "b2", "messages": [{
            "id": "m2",
            "channel": "telegram",
            "channel_username": "@bonakdarjavan",
            "content": BONAKDAR_REPRICE,
        }]})
        products = store.read("Products")
        self.assertEqual(result["status"], "success")
        self.assertFalse(result["rollback"])
        self.assertEqual(len(store.read("Offers")), 3)
        self.assertEqual(products[1][products[0].index("Sale Price")], 60000)
        self.assertEqual(products[1][products[0].index("Previous Sale Price")], 52000)

    def test_failed_batch_restores_the_previous_current_price(self):
        store = FailProductUpdates(3)
        finalize_batch(store, {"batch_id": "b1", "messages": [{
            "id": "m1",
            "channel": "telegram",
            "channel_username": "@bonakdarjavan",
            "content": BONAKDAR,
        }]})
        result = finalize_batch(store, {"batch_id": "b2", "messages": [{
            "id": "m2",
            "channel": "telegram",
            "channel_username": "@bonakdarjavan",
            "content": BONAKDAR_REPRICE,
        }]})
        products = store.read("Products")
        offers = store.read("Offers")
        self.assertTrue(result["rollback"])
        self.assertEqual(result["processed_messages"], 0)
        self.assertEqual(len(offers), 2)
        self.assertEqual(offers[1][offers[0].index("Batch ID")], "b1")
        self.assertEqual(products[1][products[0].index("Sale Price")], 52000)
        self.assertEqual(products[1][products[0].index("Previous Sale Price")], "")
        self.assertEqual(len(store.read("MessageData")), 3)

    def test_message_without_a_price_does_not_open_the_offer_log(self):
        store = MemoryStore()
        result = finalize_batch(store, {"batch_id": "b1", "messages": [{
            "id": "m1",
            "channel": "telegram",
            "channel_username": "@bonakdarjavan",
            "content": "سلام، سفارش بسته است",
        }]})
        self.assertEqual(result["status"], "success")
        self.assertNotIn("Offers", store.sheets)
        self.assertNotIn("Products", store.sheets)

    def test_clear_price_is_saved_without_a_prompt(self):
        store = MemoryStore()
        result = finalize_batch(store, {"batch_id": "b1", "messages": [{
            "id": "m1",
            "chat_id": 42,
            "channel": "telegram",
            "channel_username": "@bonakdarjavan",
            "content": BONAKDAR,
        }]})
        self.assertEqual(len(store.read("Decisions")), 1)
        self.assertEqual(len(store.read("Prompts")), 1)
        self.assertEqual(result["prompts"], [])
        self.assertEqual(result["saved"][0]["sale"], 52000)
        self.assertEqual(store.read("Items")[1][store.read("Items")[0].index("Last Sale Price")], 52000)

    def test_confirmed_sell_price_is_kept_and_a_quiet_item_leaves_the_list(self):
        store = MemoryStore()
        message = {
            "id": "m1",
            "channel": "telegram",
            "channel_username": "@bonakdarjavan",
            "content": BONAKDAR,
        }
        finalize_batch(store, {"batch_id": "b1", "messages": [message]})
        items = store.sheets["Items"]
        headers = items[0]
        items[1][headers.index("Confirmed Item Name")] = "Tuna 180g"
        items[1][headers.index("Our Sell Price")] = 58000
        items[0].append("Buyer Note")
        items[1].append("weekly")
        message["id"] = "m2"
        finalize_batch(store, {"batch_id": "b2", "messages": [message]})

        items = store.read("Items")
        headers = items[0]
        self.assertEqual(len(store.read("Decisions")), 1)
        self.assertEqual(items[1][headers.index("Confirmed Item Name")], "Tuna 180g")
        self.assertEqual(items[1][headers.index("Our Sell Price")], 58000)
        self.assertEqual(items[1][headers.index("Status")], "confirmed")
        self.assertEqual(items[1][headers.index("Buyer Note")], "weekly")

        result = refresh_buying_desk(store)
        self.assertEqual(result["decisions"], 0)
        self.assertEqual(result["items"], 1)

    def test_missing_unit_price_asks_in_the_bot_and_a_number_clears_it(self):
        store = MemoryStore()
        result = finalize_batch(store, {"batch_id": "b1", "messages": [{
            "id": "m1",
            "chat_id": 42,
            "channel": "telegram",
            "channel_username": "@top_shop_rahimi",
            "content": TOP_SHOP,
        }]})
        decisions = store.read("Decisions")
        prompts = store.read("Prompts")
        self.assertEqual(decisions[1][decisions[0].index("Reasons")], "missing unit price")
        self.assertEqual(prompts[1][prompts[0].index("Status")], "asked")
        self.assertIn("قیمت واحد پیدا نشد", prompts[1][prompts[0].index("Question")])
        self.assertEqual(result["prompts"][0]["chat_id"], "42")
        self.assertEqual(result["saved"], [])

        outcome = resolve_prompt(store, 42, "۳۰۸۳۳ تومان")
        products = store.read("Products")
        prompts = store.read("Prompts")
        self.assertTrue(outcome["understood"])
        self.assertEqual(outcome["action"], "correct")
        self.assertEqual(products[1][products[0].index("Sale Price")], 30833)
        self.assertEqual(prompts[1][prompts[0].index("Status")], "corrected")
        self.assertEqual(len(store.read("Decisions")), 1)

    def test_ok_and_skip_settle_a_doubt_without_asking_again(self):
        store = MemoryStore()
        finalize_batch(store, {"batch_id": "b1", "messages": [{
            "id": "m1",
            "chat_id": 7,
            "channel": "telegram",
            "channel_username": "@top_shop_rahimi",
            "content": TOP_SHOP,
        }]})
        accepted = resolve_prompt(store, "7", "باشه")
        self.assertEqual(accepted["action"], "accept")
        self.assertEqual(len(store.read("Decisions")), 1)
        refresh_buying_desk(store)
        self.assertEqual(len(store.read("Prompts")), 2)
        self.assertEqual(store.read("Prompts")[1][store.read("Prompts")[0].index("Status")], "accepted")

        store = MemoryStore()
        finalize_batch(store, {"batch_id": "b1", "messages": [{
            "id": "m1",
            "chat_id": 7,
            "channel": "telegram",
            "channel_username": "@top_shop_rahimi",
            "content": TOP_SHOP,
        }]})
        skipped = resolve_prompt(store, 7, "رد")
        self.assertEqual(skipped["action"], "skip")
        self.assertEqual(store.read("Products")[1][store.read("Products")[0].index("Status")], "skipped")
        self.assertEqual(len(store.read("Decisions")), 1)

    def test_a_clear_price_change_does_not_ask(self):
        store = MemoryStore()
        finalize_batch(store, {"batch_id": "b1", "messages": [{
            "id": "m1",
            "chat_id": 1,
            "channel": "telegram",
            "channel_username": "@bonakdarjavan",
            "content": BONAKDAR,
        }]})
        result = finalize_batch(store, {"batch_id": "b2", "messages": [{
            "id": "m2",
            "chat_id": 1,
            "channel": "telegram",
            "channel_username": "@bonakdarjavan",
            "content": BONAKDAR_REPRICE,
        }]})
        self.assertEqual(len(store.read("Decisions")), 1)
        self.assertEqual(result["prompts"], [])
        self.assertEqual(result["saved"][0]["sale"], 60000)

    def test_prompt_answers(self):
        self.assertEqual(parse_prompt_answer("باشه"), ("accept", None))
        self.assertEqual(parse_prompt_answer("رد"), ("skip", None))
        self.assertEqual(parse_prompt_answer("52,000"), ("correct", 52000))
        self.assertIsNone(parse_prompt_answer("این قیمت عجیبه"))

    def test_invalid_service_account_json_is_rejected(self):
        previous = os.environ.get("GOOGLE_SERVICE_ACCOUNT_JSON")
        os.environ["GOOGLE_SERVICE_ACCOUNT_JSON"] = '{"type":"not-a-key"}'
        try:
            with self.assertRaises(ValueError):
                load_service_account_info()
        finally:
            if previous is None:
                os.environ.pop("GOOGLE_SERVICE_ACCOUNT_JSON", None)
            else:
                os.environ["GOOGLE_SERVICE_ACCOUNT_JSON"] = previous


class RecordingSheets:
    def __init__(self, row_count=1000, column_count=40):
        self.calls = []
        self.row_count = row_count
        self.column_count = column_count

    def get_spreadsheet(self, fields):
        self.calls.append(("meta", fields))
        return {"sheets": [{"properties": {
            "title": "Products",
            "sheetId": 3,
            "gridProperties": {"rowCount": self.row_count, "columnCount": self.column_count},
        }}]}

    def values_get(self, range_name):
        self.calls.append(("get", range_name))
        return {"values": [["Sale Price"], ["52000"]]}

    def values_get_unformatted(self, range_name):
        self.calls.append(("get_unformatted", range_name))
        return {"values": [["Sale Price"], [52000]]}

    def values_append(self, range_name, value_input, insert_data, body):
        self.calls.append(("append", range_name, value_input, insert_data, body))
        return {}

    def values_update(self, range_name, value_input, body):
        self.calls.append(("update", range_name, value_input, body))
        return {}

    def values_batch_update(self, value_input, body):
        self.calls.append(("batch_values", value_input, body))
        return {}

    def batch_update(self, body):
        self.calls.append(("batch", body))
        return {}


class SheetTransportTests(unittest.TestCase):
    def test_product_book_is_not_updated_when_offer_append_is_missing_or_duplicated(self):
        store = MemoryStore()
        store.sheets['Offers'] = [['Offer ID'], ['offer-1'], ['offer-1']]
        with self.assertRaisesRegex(RuntimeError, 'offer_write_unverified'):
            _verify_offer_ids_written(store, ['offer-1'])
        store.sheets['Offers'] = [['Offer ID']]

        class LostOfferStore(MemoryStore):
            def append(self, name, rows):
                if name != 'Offers':
                    super().append(name, rows)

        store = LostOfferStore()
        result = import_product_data(store, {
            'id':'message-1','batch_id':'batch-1','channel':'telegram',
            'channel_username':'@supplier','timestamp':'2026-11-01T10:00:00Z',
            'source_timestamp_basis':'supplier_channel_forward','content':'Tea offer',
        }, prepared_products=[{
            'name':'Tea','sale_price':50000,'consumer_price':75000,'actual_price':75000,
            'price':50000,'currency':'IRT','packaging':'12 عددی','stock_status':'Unknown',
            'confidence':0.99,'extraction_confidence':0.99,
        }])
        self.assertFalse(result['success'])
        self.assertEqual(len(store.read('Products')), 1)

    def test_sheet_append_helper_uses_atomic_append_without_row_number_read(self):
        class AppendStore:
            def __init__(self):
                self.rows = []
                self.read_called = False
            def append(self, name, rows):
                self.rows.append((name, rows))
            def read(self, name):
                self.read_called = True
                raise AssertionError('append must not depend on a cached row count')

        store = AppendStore()
        _append_at_next_row(store, 'Offers', ['Offer ID'], [['offer-1']])
        self.assertFalse(store.read_called)
        self.assertEqual(store.rows, [('Offers', [['offer-1']])])

    def test_read_and_append_use_small_rest_calls(self):
        http = RecordingSheets()
        store = GoogleSheetStore("sheet-id", {}, http=http)
        self.assertEqual(store.read("Products"), [["Sale Price"], ["52000"]])
        store.append("Offers", [["a", "b"]])
        self.assertEqual(http.calls[0], ("get", "'Products'"))
        self.assertEqual(http.calls[1][0], "append")
        self.assertEqual(http.calls[1][1], "'Offers'!A1:B1")
        self.assertEqual(http.calls[1][4], {"values": [["a", "b"]]})

    def test_fresh_unformatted_read_uses_google_sheets_raw_values(self):
        http = RecordingSheets()
        store = GoogleSheetStore("sheet-id", {}, http=http)
        self.assertEqual(store.read_fresh_unformatted("Products"), [["Sale Price"], [52000]])
        self.assertEqual(http.calls, [("get_unformatted", "'Products'")])

    def test_rest_client_requests_unformatted_values(self):
        seen = {}

        def transport(method, path, params, body):
            seen.update(method=method, path=path, params=params, body=body)
            return {"values": [[52000]]}

        client = SheetsRest("sheet-id", transport=transport)
        self.assertEqual(client.values_get_unformatted("'Products'!A2"), {"values": [[52000]]})
        self.assertEqual(seen["params"], {"valueRenderOption": "UNFORMATTED_VALUE"})

    def test_one_batch_reads_a_sheet_once(self):
        http = RecordingSheets()
        store = GoogleSheetStore("sheet-id", {}, http=http)
        self.assertEqual(store.read("Products"), [["Sale Price"], ["52000"]])
        store.write_rows("Products", 3, [["60000"]])
        store.append("Products", [["70000"]])
        self.assertEqual(store.read("Products"), [["Sale Price"], ["52000"], ["60000"], ["70000"]])
        gets = [call for call in http.calls if call[0] == "get"]
        self.assertEqual(len(gets), 1)

    def test_a_short_grid_grows_before_the_write(self):
        http = RecordingSheets(row_count=1, column_count=1)
        store = GoogleSheetStore("sheet-id", {}, http=http)
        store.write_rows("Products", 2, [["52000", "65000"]])
        self.assertEqual(http.calls[0][0], "meta")
        self.assertEqual(http.calls[1][0], "batch")
        growth = http.calls[1][1]["requests"]
        self.assertEqual(growth[0]["appendDimension"]["dimension"], "ROWS")
        self.assertEqual(growth[1]["appendDimension"]["dimension"], "COLUMNS")
        self.assertEqual(http.calls[2][0], "update")
        self.assertEqual(http.calls[2][1], "'Products'!A2:B2")

    def test_field_reconciliation_writes_only_changed_cells_in_one_batch(self):
        http = RecordingSheets()
        store = GoogleSheetStore("sheet-id", {}, http=http)
        store.read("Products")
        store.write_cells("Products", 2, ["Sale Price", "Consumer Price"],
                          {"Sale Price": 53000, "Consumer Price": 70000})
        batch = next(call for call in http.calls if call[0] == "batch_values")
        self.assertEqual(batch[1], "RAW")
        self.assertEqual(batch[2]["data"], [
            {"range": "'Products'!A2:A2", "values": [[53000]]},
            {"range": "'Products'!B2:B2", "values": [[70000]]},
        ])
        self.assertEqual(store.read("Products")[1], [53000, 70000])

    def test_rest_client_encodes_the_sheet_range(self):
        seen = {}

        def transport(method, path, params, body):
            seen["method"] = method
            seen["path"] = path
            seen["params"] = params
            seen["body"] = body
            return {"values": [["ok"]]}

        client = SheetsRest("sheet id", transport=transport)
        self.assertEqual(client.values_get("'Offers'"), {"values": [["ok"]]})
        self.assertEqual(seen["method"], "GET")
        self.assertEqual(seen["path"], "/v4/spreadsheets/sheet%20id/values/%27Offers%27")
        client.values_append("'Offers'!A1:A1", "RAW", "INSERT_ROWS", {"values": [["1"]]})
        self.assertTrue(seen["path"].endswith(":append"))
        self.assertEqual(seen["params"]["valueInputOption"], "RAW")

    def test_import_does_not_load_the_discovery_client(self):
        import sys
        self.assertNotIn("googleapiclient", sys.modules)
        self.assertNotIn("telegram", sys.modules)
        self.assertNotIn("pandas", sys.modules)
        release_idle_memory()


if __name__ == "__main__":
    unittest.main()
