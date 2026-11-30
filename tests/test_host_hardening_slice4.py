"""Slice 4 — host-app hardening: dedupe, fail-closed guards, write validation.

Negative control: these tests FAIL against the pre-fix code at the first
assertion of each test (except the scheduler defence-in-depth checks, which
were already fail-closed via staging validation and are locked in here).
Run from tests/:  PYTHONPATH=..:. python3 -m unittest test_host_hardening_slice4
"""
import json
import os
import tempfile
import unittest
from datetime import datetime, timedelta, timezone
from pathlib import Path
from unittest.mock import patch

from catalog.extract import OFFER_HEADERS, PRODUCT_HEADERS
from catalog.gemini import parse_message_products
from catalog.product_identity import (
    AmbiguousProductIdentity,
    canonical_name_key,
    find_product_ids_by_name,
    resolve_product_id,
    sanitize_price,
)
from catalog.sync import (
    MemoryStore,
    _offer_fields,
    _product_id_for_offer,
    _product_row,
    finalize_batch,
)
from reference_fixtures import staged_candidate
from reference_import.importer import HEADERS
from reference_import.matching import ambiguous_reference_names, candidate_match
from reference_import.refresh_scheduler import ReferenceRefreshScheduler


def product_rows(entries):
    """Sheet rows (header + data) for (product_id, name, channel) entries."""
    rows = [list(PRODUCT_HEADERS)]
    for product_id, name, channel in entries:
        row = [""] * len(PRODUCT_HEADERS)
        row[PRODUCT_HEADERS.index("Product ID")] = product_id
        row[PRODUCT_HEADERS.index("Product Name")] = name
        row[PRODUCT_HEADERS.index("Channel Username")] = channel
        rows.append(row)
    return rows


def reference_row(name="چای", brand="الف", variant="", count=12,
                  unit=40000, package=480000, code="10"):
    row = [""] * len(HEADERS)
    row[0] = row[1] = row[2] = name
    row[3] = package
    row[4] = unit
    row[6] = count
    row[11] = variant
    row[12] = brand
    row[16] = code
    return row


class CanonicalNameKeyTests(unittest.TestCase):
    def test_arabic_letters_digits_punctuation_and_spacing_fold(self):
        self.assertEqual(
            canonical_name_key("چاي شهرزاد ۴۰۰گرمي!"),
            canonical_name_key("چای شهرزاد 400 گرمی"),
        )

    def test_different_products_stay_different(self):
        self.assertNotEqual(
            canonical_name_key("چای شهرزاد 400 گرمی"),
            canonical_name_key("چای شهرزاد 500 گرمی"),
        )
        self.assertNotEqual(canonical_name_key("چای"), canonical_name_key("قهوه"))

    def test_empty_name_has_empty_key(self):
        self.assertEqual(canonical_name_key(""), "")
        self.assertEqual(canonical_name_key(None), "")


class ResolveProductIdTests(unittest.TestCase):
    def test_spelling_variant_reuses_existing_product_id(self):
        records = [
            {"Product ID": "p_existing", "Product Name": "چاي شهرزاد 400گرمي",
             "Channel Username": "@bonakdarjavan"},
        ]
        self.assertEqual(
            resolve_product_id(records, "چای شهرزاد ۴۰۰ گرمی", "@bonakdarjavan"),
            "p_existing",
        )

    def test_unknown_name_returns_empty_for_new_product(self):
        self.assertEqual(resolve_product_id([], "چای تازه", "@bonakdarjavan"), "")

    def test_same_name_other_channel_does_not_match(self):
        records = [
            {"Product ID": "p_other", "Product Name": "چای شهرزاد",
             "Channel Username": "@other"},
        ]
        self.assertEqual(
            resolve_product_id(records, "چای شهرزاد", "@bonakdarjavan"), "")

    def test_ambiguous_name_fails_closed(self):
        records = [
            {"Product ID": "p_one", "Product Name": "چای شهرزاد",
             "Channel Username": "@bonakdarjavan"},
            {"Product ID": "p_two", "Product Name": "چاي شهرزاد",
             "Channel Username": "@bonakdarjavan"},
        ]
        with self.assertRaises(AmbiguousProductIdentity):
            resolve_product_id(records, "چای شهرزاد", "@bonakdarjavan")
        self.assertEqual(
            sorted(find_product_ids_by_name(records, "چای شهرزاد", "@bonakdarjavan")),
            ["p_one", "p_two"],
        )

    def test_same_product_id_listed_twice_is_not_ambiguous(self):
        records = [
            {"Product ID": "p_one", "Product Name": "چای شهرزاد",
             "Channel Username": "@bonakdarjavan"},
            {"Product ID": "p_one", "Product Name": "چاي شهرزاد",
             "Channel Username": "@bonakdarjavan"},
        ]
        self.assertEqual(
            resolve_product_id(records, "چای شهرزاد", "@bonakdarjavan"), "p_one")


class SanitizePriceTests(unittest.TestCase):
    def test_zero_or_missing_price_is_missing_not_zero(self):
        self.assertIsNone(sanitize_price(0))
        self.assertIsNone(sanitize_price(None))
        self.assertIsNone(sanitize_price(""))
        self.assertIsNone(sanitize_price("0"))

    def test_positive_price_passes_through_as_int(self):
        self.assertEqual(sanitize_price(52000), 52000)
        self.assertEqual(sanitize_price("52000"), 52000)

    def test_negative_or_invalid_price_is_rejected(self):
        for bad in (-1, -500, True, "abc", "12.5x"):
            with self.subTest(bad=bad):
                with self.assertRaises(ValueError):
                    sanitize_price(bad)


class GeminiHardeningTests(unittest.TestCase):
    def test_duplicate_model_items_do_not_create_duplicate_products(self):
        item = {"name": "محصول نمونه", "unit_price": 10000, "confidence": 0.99}
        content = "محصول نمونه\nقیمت واحد: ۱۰۰۰۰ تومان"
        products = parse_message_products(
            json.dumps([dict(item), dict(item)], ensure_ascii=False),
            content, "@supplier")
        self.assertEqual(len(products), 1)
        self.assertEqual(products[0]["sale_price"], 10000)

    def test_size_variants_with_same_title_stay_separate(self):
        content = ("محصول نمونه\n500 گرم\nقیمت واحد: ۱۰۰۰۰ تومان\n"
                   "1000 گرم\nقیمت واحد: ۱۸۰۰۰ تومان")
        items = [
            {"name": "محصول نمونه", "unit_price": 10000, "weight": "500 g",
             "confidence": 0.99},
            {"name": "محصول نمونه", "unit_price": 18000, "weight": "1000 g",
             "confidence": 0.99},
        ]
        products = parse_message_products(
            json.dumps(items, ensure_ascii=False), content, "@supplier")
        self.assertEqual(len(products), 2)

    def test_missing_sale_price_is_marked_missing_not_zero(self):
        products = parse_message_products(
            json.dumps([{"name": "محصول", "confidence": 0.9}], ensure_ascii=False),
            "محصول", "@supplier")
        self.assertEqual(len(products), 1)
        self.assertIsNone(products[0]["sale_price"])
        self.assertIsNone(products[0]["price"])
        self.assertTrue(products[0]["price_missing"])
        self.assertTrue(products[0]["needs_review"])

    def test_present_sale_price_is_not_marked_missing(self):
        content = "محصول نمونه\nقیمت واحد: ۱۰۰۰۰ تومان"
        products = parse_message_products(
            json.dumps([{"name": "محصول نمونه", "unit_price": 10000,
                         "confidence": 0.99}], ensure_ascii=False),
            content, "@supplier")
        self.assertEqual(products[0]["sale_price"], 10000)
        self.assertFalse(products[0]["price_missing"])


class SyncOfferProductIdTests(unittest.TestCase):
    def test_reextract_spelling_variant_reuses_existing_product_id(self):
        rows = product_rows([
            ("p_existing", "چاي شهرزاد 400گرمي", "@bonakdarjavan"),
        ])
        product = {"name": "چای شهرزاد ۴۰۰ گرمی", "package_count": 1}
        self.assertEqual(
            _product_id_for_offer(product, "@bonakdarjavan", rows), "p_existing")

    def test_ambiguous_reextract_name_fails_closed(self):
        rows = product_rows([
            ("p_one", "چای شهرزاد", "@bonakdarjavan"),
            ("p_two", "چاي شهرزاد", "@bonakdarjavan"),
        ])
        product = {"name": "چای شهرزاد", "package_count": 1}
        with self.assertRaises(AmbiguousProductIdentity):
            _product_id_for_offer(product, "@bonakdarjavan", rows)

    def test_zero_sale_price_is_never_written_to_sheets(self):
        product = {"name": "محصول", "sale_price": 0, "price": 0,
                   "consumer_price": 0, "actual_price": 0, "package_price": 0,
                   "detected_price": 0}
        message = {"channel_username": "@supplier", "channel": "telegram"}
        fields = _offer_fields(product, message, "offer:1", "2026-11-30T00:00:00.000Z", "")
        for key in ("Sale Price", "Price", "Consumer Price", "Actual Price",
                    "Package Price", "Detected Price"):
            self.assertEqual(fields[key], "", key)
        row = _product_row(list(PRODUCT_HEADERS), dict(product), message)
        for key in ("Sale Price", "Price", "Consumer Price", "Double Pack Price",
                    "Double Pack Consumer Price"):
            self.assertEqual(row[PRODUCT_HEADERS.index(key)], "", key)

    def test_positive_sale_price_still_writes(self):
        product = {"name": "محصول", "sale_price": 52000, "price": 52000,
                   "consumer_price": 65000, "actual_price": 65000}
        message = {"channel_username": "@supplier", "channel": "telegram"}
        fields = _offer_fields(product, message, "offer:1", "2026-11-30T00:00:00.000Z", "")
        self.assertEqual(fields["Sale Price"], 52000)
        self.assertEqual(fields["Consumer Price"], 65000)


def _extracted(name, price=50000):
    return [{
        "name": name, "sale_price": price, "price": price,
        "actual_price": 65000, "consumer_price": 65000,
        "package_price": price, "package_count": 1, "price_type": "unit",
        "currency": "IRT", "stock_status": "Available",
        "confidence": 0.99, "extraction_confidence": 0.99,
    }]


def _message(batch, post, content):
    return {
        "id": post, "channel": "telegram", "channel_username": "@bonakdarjavan",
        "content": content, "timestamp": "2026-11-30T10:00:00+00:00",
        "source_timestamp_basis": "supplier_channel_update",
    }


class ReextractEndToEndTests(unittest.TestCase):
    def test_reextract_spelling_variant_creates_no_second_product(self):
        store = MemoryStore()
        content = "چای شهرزاد\nقیمت واحد: ۵۰۰۰۰ تومان"
        with patch("catalog.sync._extract_supplier_products",
                   side_effect=[_extracted("چاي شهرزاد 400گرمي"),
                                _extracted("چای شهرزاد ۴۰۰ گرمی")]):
            first = finalize_batch(store, {
                "batch_id": "batch-1", "expected_count": 1,
                "messages": [_message("batch-1", "post-1", content)]})
            second = finalize_batch(store, {
                "batch_id": "batch-2", "expected_count": 1,
                "messages": [_message("batch-2", "post-2", content)]})
        self.assertEqual(first["status"], "success")
        self.assertEqual(second["status"], "success")
        products = store.read("Products")
        self.assertEqual(len(products) - 1, 1)
        offers = store.read("Offers")
        offer_headers = offers[0]
        product_ids = {row[offer_headers.index("Product ID")] for row in offers[1:]}
        self.assertEqual(len(product_ids), 1)
        product_id = products[1][products[0].index("Product ID")]
        self.assertEqual(product_ids, {product_id})

    def test_ambiguous_reextract_is_skipped_without_creating_a_product(self):
        store = MemoryStore()
        store.ensure("Products", PRODUCT_HEADERS)
        rows = product_rows([
            ("p_one", "چای شهرزاد", "@bonakdarjavan"),
            ("p_two", "چاي شهرزاد", "@bonakdarjavan"),
        ])
        store.write_rows("Products", 1, rows)
        content = "چای شهرزاد\nقیمت واحد: ۵۰۰۰۰ تومان"
        with patch("catalog.sync._extract_supplier_products",
                   side_effect=[_extracted("چای شهرزاد")]):
            result = finalize_batch(store, {
                "batch_id": "batch-1", "expected_count": 1,
                "messages": [_message("batch-1", "post-1", content)]})
        self.assertEqual(result["status"], "success")
        products = store.read("Products")
        self.assertEqual(len(products) - 1, 2)
        offers = store.read("Offers")
        self.assertEqual(len(offers), 1)


class ReferenceMatchingHardeningTests(unittest.TestCase):
    def test_same_name_two_reference_ids_is_ambiguous(self):
        rows = [reference_row(name="چای", brand="الف", code="1"),
                reference_row(name="چاي", brand="ب", code="2")]
        self.assertEqual(ambiguous_reference_names(rows), {
            canonical_name_key("چای"): ["1", "2"],
        })

    def test_attribute_pick_does_not_override_duplicate_reference_name(self):
        rows = [reference_row(name="چای", brand="الف", code="1"),
                reference_row(name="چاي", brand="ب", code="2")]
        result = candidate_match({"name": "چای", "brand": "الف"}, rows)
        self.assertEqual(result["state"], "needs_review")
        self.assertEqual(result["reason"], "ambiguous_reference_name")
        self.assertEqual(result["candidates"], [])

    def test_unique_reference_name_still_matches(self):
        rows = [reference_row(name="چای", brand="الف", code="1")]
        result = candidate_match({"name": "چای", "brand": "الف"}, rows)
        self.assertEqual(result["state"], "candidate")
        self.assertEqual(result["candidates"][0]["reference_id"], "1")


class RefreshSchedulerHardeningTests(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.path = str(Path(self.tmp.name) / "reference.sqlite")
        self.scheduler = ReferenceRefreshScheduler(self.path, owner_ids=["wp:7"])
        self.now = datetime(2026, 10, 28, 12, tzinfo=timezone.utc)

    def _snapshot_ids(self):
        from reference_import.snapshots import ReferenceStore
        gate = ReferenceStore(self.path, owner_ids=["wp:7"])
        return [item["snapshot_id"] for item in gate.snapshots()["snapshots"]]

    def test_garbage_refresh_result_stages_nothing(self):
        for bad in (None, {}, {"rows": []}, {"rows": [{"name": "x"}]}):
            with self.subTest(bad=bad):
                result = self.scheduler.run_if_due(
                    lambda b=bad: b, now=self.now, force=True)
                self.assertEqual(result["state"], "failed")
                self.assertEqual(self._snapshot_ids(), [])
                self.now += timedelta(minutes=2)

    def test_api_failure_stages_nothing(self):
        from reference_import.importer import ImportFailure
        result = self.scheduler.run_if_due(
            lambda: (_ for _ in ()).throw(
                ImportFailure("rezvan unreachable", code="woocommerce_transport_failed")),
            now=self.now)
        self.assertEqual(result["state"], "failed")
        self.assertEqual(self._snapshot_ids(), [])

    def test_valid_refresh_still_stages(self):
        result = self.scheduler.run_if_due(
            lambda: staged_candidate(self.now.isoformat()), now=self.now)
        self.assertEqual(result["state"], "staged")
        self.assertEqual(len(self._snapshot_ids()), 1)


if __name__ == "__main__":
    unittest.main()
