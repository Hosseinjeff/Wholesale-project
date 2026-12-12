import json
import os
import unittest
from unittest.mock import patch

from catalog.gemini import (
    GeminiError,
    ai_extraction_configured,
    extract_message_products,
    parse_message_products,
)
from catalog.extract import quality_check
from catalog.sync import MemoryStore, _process_batch_products, _records, import_product_data


class FakeResponse:
    status_code = 200

    def __init__(self, text):
        self.text = text

    def json(self):
        return {'candidates': [{'finishReason': 'STOP', 'content': {
            'parts': [{'text': self.text}]}}]}


class FakeSession:
    def __init__(self, text):
        self.response = FakeResponse(text)
        self.call = None

    def post(self, url, **kwargs):
        self.call = (url, kwargs)
        return self.response


class SequenceSession:
    def __init__(self, texts):
        self.responses = [FakeResponse(text) for text in texts]
        self.calls = []

    def post(self, url, **kwargs):
        self.calls.append((url, kwargs))
        return self.responses.pop(0)


class FailureResponse:
    status_code = 429

    def json(self):
        return {'error': {'message': 'sensitive provider response detail'}}


class FailureSession:
    def post(self, url, **kwargs):
        return FailureResponse()


class FlakyOffersStore(MemoryStore):
    def __init__(self):
        super().__init__()
        self.failed_once = False

    def append(self, name, rows):
        if name == 'Offers' and not self.failed_once:
            self.failed_once = True
            raise RuntimeError('temporary write failure')
        super().append(name, rows)


class GeminiExtractionTests(unittest.TestCase):
    def test_source_stock_words_are_normalized_without_assuming_availability(self):
        item={'name':'چای نمونه','unit_price':12000,'sale_price':12000,
              'currency':'IRT','confidence':0.96,'stock_status':'Unknown'}
        out=parse_message_products(json.dumps([item],ensure_ascii=False),
            'چای نمونه\nقیمت واحد: ۱۲٬۰۰۰ تومان\nموجود نداریم','@supplier')[0]
        self.assertEqual(out['stock_status'],'Out of Stock')
        unknown=parse_message_products(json.dumps([item],ensure_ascii=False),
            'چای نمونه\nقیمت واحد: ۱۲٬۰۰۰ تومان','@supplier')[0]
        self.assertEqual(unknown['stock_status'],'Unknown')

    def test_invalid_json_response_gets_one_constrained_retry(self):
        valid = json.dumps([{
            'name': 'چای', 'sale_price': 10000, 'price_type': 'unit',
            'currency': 'IRT', 'confidence': 0.96,
        }], ensure_ascii=False)
        session = SequenceSession(['not-json', valid])
        with patch.dict(os.environ, {'GOOGLE_API_KEY': 'test-key'}, clear=True):
            products = extract_message_products('چای\nهر کیلو: ۱۰/۰۰۰ تومان',
                                                '@supplier', session=session)
        self.assertEqual(len(session.calls), 2)
        self.assertEqual(products[0]['name'], 'چای')
        retry_prompt = session.calls[1][1]['json']['contents'][0]['parts'][0]['text']
        self.assertIn('previous response was not valid JSON', retry_prompt)

    def test_invalid_json_after_retry_has_bounded_diagnostic(self):
        session = SequenceSession(['not-json', 'still-not-json'])
        with patch.dict(os.environ, {'GOOGLE_API_KEY': 'test-key'}, clear=True):
            with self.assertRaisesRegex(GeminiError, 'after one retry'):
                extract_message_products('supplier post', '@supplier', session=session)
        self.assertEqual(len(session.calls), 2)

    def test_provider_http_failure_exposes_status_without_response_body(self):
        with patch.dict(os.environ, {'GOOGLE_API_KEY':'test-key'}, clear=True):
            with self.assertRaisesRegex(GeminiError, 'HTTP 429') as raised:
                extract_message_products('supplier post', '@supplier', session=FailureSession())
        self.assertNotIn('sensitive provider response detail', str(raised.exception))

    def test_ai_extraction_requires_key_and_ignores_mode(self):
        with patch.dict(os.environ, {}, clear=True):
            self.assertFalse(ai_extraction_configured())
        with patch.dict(os.environ, {
            'EXTRACTION_MODE': 'regex', 'GOOGLE_API_KEY': 'test-key',
        }, clear=True):
            self.assertTrue(ai_extraction_configured())

    def test_extraction_accepts_only_message_text(self):
        from catalog import gemini
        session=FakeSession('[]')
        extract_message_products('caption text','@supplier',api_key='synthetic',session=session)
        parts=session.call[1]['json']['contents'][0]['parts']
        self.assertTrue(all(set(part)=={'text'} for part in parts))
        self.assertFalse(hasattr(gemini,'extract_text_from_image'))

    def test_extraction_policy_is_explicitly_text_only(self):
        from catalog import gemini
        self.assertIn('text-only',gemini._EXTRACTION_POLICY_REVISION)

    def test_environment_key_and_conservative_price_roles(self):
        title = 'تن ماهی 24 عددی'
        response = json.dumps([{
            'name': title, 'package_price': 24000, 'package_count': 24,
            'consumer_price': 2000, 'currency': 'TOMAN', 'confidence': 0.97,
        }], ensure_ascii=False)
        session = FakeSession(response)
        with patch.dict(os.environ, {'GOOGLE_API_KEY': 'test-key'}, clear=True):
            products = extract_message_products(
                title + '\nقیمت باکس: ۲۴٬۰۰۰ تومان\nقیمت مصرف کننده: ۲٬۰۰۰ تومان',
                '@supplier', session=session)
        product = products[0]
        self.assertEqual(product['sale_price'], 1000)
        self.assertEqual(product['package_price'], 24000)
        self.assertEqual(product['consumer_price'], 2000)
        self.assertEqual(product['currency'], 'IRT')
        self.assertFalse(product['needs_review'])
        url, kwargs = session.call
        self.assertIn('gemini-3.5-flash-lite:generateContent', url)
        self.assertEqual(kwargs['headers']['x-goog-api-key'], 'test-key')
        self.assertNotIn('test-key', url)
        self.assertEqual(kwargs['json']['generationConfig']['responseMimeType'], 'application/json')

    def test_ambiguous_supplier_price_is_held_for_review(self):
        product = parse_message_products(json.dumps([{
            'name': 'محصول', 'package_price': 50000, 'price_type': 'package',
            'package_count': 6, 'confidence': 0.95,
        }]), 'price 50000', '@supplier')[0]
        self.assertIsNone(product['sale_price'])
        self.assertTrue(product['price_missing'])
        self.assertEqual(product['price_type'], 'needs_review')
        self.assertEqual(product['detected_price'], 50000)
        self.assertEqual(product['source_price_amount'], 50000)
        self.assertIsNone(product['package_price'])
        self.assertIsNone(product['consumer_price'])
        self.assertTrue(product['needs_review'])
        self.assertIn('no confirmed unit/package basis', product['review_reason'])

    def test_model_unit_field_without_source_label_stays_in_review(self):
        title = 'محصول 6ع'
        product = parse_message_products(json.dumps([{
            'name': title, 'unit_price': 50000, 'package_count': 6,
            'currency': 'IRT', 'confidence': 0.99,
        }], ensure_ascii=False), title, '@supplier')[0]
        self.assertIsNone(product['sale_price'])
        self.assertTrue(product['price_missing'])
        self.assertEqual(product['detected_price'], 50000)
        self.assertEqual(product['price_type'], 'needs_review')
        self.assertTrue(product['needs_review'])
        self.assertIn('no confirmed unit/package basis', product['review_reason'])

    def test_source_unit_label_resolves_model_unit_role(self):
        title = 'محصول نمونه'
        product = parse_message_products(json.dumps([{
            'name': title, 'sale_price': 50000, 'price_type': 'unit',
            'currency': 'IRT', 'confidence': 0.99, 'needs_review': True,
            'review_reason': 'supplier price role is unclear',
        }], ensure_ascii=False), title + '\nقیمت تکی: ۵۰٬۰۰۰ تومان', '@supplier')[0]
        self.assertEqual(product['sale_price'], 50000)
        self.assertEqual(product['price_type'], 'unit')
        self.assertFalse(product['needs_review'])

    def test_variant_suffix_uses_base_title_price_context_and_keeps_both_prices(self):
        base = 'نودل لیوانی شف هو،۱۲ عددی'
        title = base + ' سبزیجات'
        content = (
            base + '\n'
            'تعداد در کارتن: ۱۲ عدد\n'
            'قیمت فروش ما: ۷۵/۰۰۰ تومان\n'
            'قیمت مصرف کننده: ۱۳۰/۰۰۰ تومان'
        )
        product = parse_message_products(json.dumps([{
            'name': title, 'variation_type': 'سبزیجات', 'package_count': 12,
            'currency': 'IRT', 'confidence': 0.70, 'needs_review': True,
            'review_reason': 'supplier unit price is missing',
        }], ensure_ascii=False), content, '@supplier')[0]
        self.assertEqual(product['name'], title)
        self.assertEqual(product['variation_type'], 'سبزیجات')
        self.assertEqual(product['sale_price'], 75000)
        self.assertEqual(product['detected_price'], 75000)
        self.assertEqual(product['actual_price'], 130000)
        self.assertEqual(product['price_type'], 'unit')
        self.assertEqual(product['confidence'], 0.95)
        self.assertFalse(product['needs_review'])

    def test_bare_variant_list_keeps_shared_price_evidence_and_expands_products(self):
        base = 'نودل لیوانی شف هو،۱۲ عددی'
        title = base + ' سبزیجات'
        content = (
            base + '\n'
            'گوشت،مرغ،فلفلی،قارچ پنیر،سبزیجات\n'
            'قیمت فروش ما: ۷۵/۰۰۰ تومان\n'
            'قیمت مصرف کننده: ۱۳۰/۰۰۰ تومان'
        )
        products = parse_message_products(json.dumps([{
            'name': title, 'variant': 'سبزیجات', 'package_count': 12,
            'confidence': 0.70, 'needs_review': True,
            'review_reason': 'supplier unit price is missing',
        }], ensure_ascii=False), content, '@supplier')

        self.assertEqual([product['variation_type'] for product in products], [
            'گوشت', 'مرغ', 'فلفلی', 'قارچ پنیر', 'سبزیجات',
        ])
        for product in products:
            with self.subTest(variant=product['variation_type']):
                self.assertEqual(product['name'], base + ' ' + product['variation_type'])
                self.assertEqual(product['sale_price'], 75000)
                self.assertEqual(product['actual_price'], 130000)
                self.assertEqual(product['package_count'], 12)
                self.assertEqual(product['price_type'], 'unit')
                self.assertFalse(product['needs_review'])

    def test_parenthetical_color_variants_expand_and_keep_scoped_consumer_prices(self):
        title = 'کیکس مکس قوطی در ۳ طعم(زرد و آبی و بنفش)'
        content = (
            title + '\nباکس :۲۴عددی\n'
            'بنفش با قیمت مصرف: ۱۴۵/۰۰۰تومن\n'
            'آبی و زرد بدون قیمت مصرف'
        )
        products = parse_message_products(json.dumps([{
            'name': title, 'variation_type': '(زرد و آبی و بنفش) زرد',
            'package_count': 24, 'unit_price': 66250, 'consumer_price': 145000,
            'currency': 'IRT', 'confidence': 0.98,
        }], ensure_ascii=False), content, '@supplier')

        self.assertEqual([row['variation_type'] for row in products], ['زرد', 'آبی', 'بنفش'])
        self.assertEqual([row['name'] for row in products], [
            'کیکس مکس قوطی طعم زرد', 'کیکس مکس قوطی طعم آبی', 'کیکس مکس قوطی طعم بنفش',
        ])
        self.assertEqual([row['consumer_price'] for row in products], [None, None, 145000])
        self.assertEqual([row['package_count'] for row in products], [24, 24, 24])
        self.assertTrue(all(row['needs_review'] for row in products),
                        'the carton count label is not a supplier price')

    def test_variant_specific_supplier_and_consumer_prices_are_not_shared(self):
        title = 'آبمیوه سون ۲۲۰ میلی لیتر'
        content = (
            title + '\nطعم‌ها: انبه،هلو\n'
            'انبه قیمت فروش ما: ۱۸/۵۰۰ تومان\n'
            'هلو قیمت فروش ما: ۲۰/۰۰۰ تومان\n'
            'انبه قیمت مصرف کننده: ۵۰/۰۰۰ تومان\n'
            'هلو قیمت مصرف کننده: ۵۵/۰۰۰ تومان'
        )
        products = parse_message_products(json.dumps([{
            'name': title, 'variation_type': 'طعم انبه', 'unit_price': 18500,
            'consumer_price': 50000, 'package_count': 36,
            'currency': 'IRT', 'confidence': 0.98,
        }], ensure_ascii=False), content, '@supplier')

        self.assertEqual([row['variation_type'] for row in products], ['انبه', 'هلو'])
        self.assertEqual([row['sale_price'] for row in products], [18500, 20000])
        self.assertEqual([row['consumer_price'] for row in products], [50000, 55000])
        self.assertTrue(all(not row['needs_review'] for row in products))

    def test_available_prefix_is_not_part_of_expanded_variant(self):
        title = 'آبمیوه شیشه ای موکوکوکو(تیکه نارگیل)'
        content = (
            title + '\nطعم های موجود : بلوبری،هندوانه،نارگیل،پرتقال،طالبی،توت فرنگی و انبه\n'
            'کارتن ۱۲ عددی\nقیمت فروش ما: ۵۵/۰۰۰ تومان\n'
            'قیمت مصرف کننده: ۱۰۰/۰۰۰ تومان'
        )
        products = parse_message_products(json.dumps([{
            'name': title + ' بلوبری', 'variation_type': 'موجود : بلوبری',
            'unit_price': 55000, 'consumer_price': 100000, 'package_count': 12,
            'currency': 'IRT', 'confidence': 0.98,
        }], ensure_ascii=False), content, '@supplier')

        self.assertEqual([row['variation_type'] for row in products], [
            'بلوبری', 'هندوانه', 'نارگیل', 'پرتقال', 'طالبی', 'توت فرنگی', 'انبه',
        ])
        self.assertTrue(all('موجود' not in row['name'] for row in products))
        self.assertTrue(all(row['sale_price'] == 55000 for row in products))
        self.assertTrue(all(row['consumer_price'] == 100000 for row in products))

    def test_bare_variant_line_expands_even_when_model_omits_variant(self):
        title = 'آبمیوه سون ۲۲۰ میلی لیتر'
        content = (
            title + '\nانبه،هلو\nتعداد در کارتن ۳۶ عدد\n'
            'قیمت فروش ما: ۱۸/۵۰۰ تومان\nقیمت مصرف کننده: ۵۰/۰۰۰ تومان'
        )
        products = parse_message_products(json.dumps([{
            'name': title, 'unit_price': 18500, 'consumer_price': 50000,
            'package_count': 36, 'currency': 'IRT', 'confidence': 0.98,
        }], ensure_ascii=False), content, '@supplier')

        self.assertEqual([row['variation_type'] for row in products], ['انبه', 'هلو'])
        self.assertEqual([row['name'] for row in products], [title + ' انبه', title + ' هلو'])
        self.assertTrue(all(row['sale_price'] == 18500 for row in products))
        self.assertTrue(all(row['consumer_price'] == 50000 for row in products))

    def test_flavor_suffix_with_taam_marker_uses_unique_base_title(self):
        base = 'آبمیوه تتراپک سون،۲۲۰ میلی لیتر'
        title = base + ' طعم هلو'
        content = (
            base + '\n'
            'طعم های: انبه،آناناس،سیب موز،انار،آلبالو،پرتقال و هلو\n'
            'تعداد در کارتن ۳۶ عدد\n'
            'قیمت فروش ما: ۱۸/۵۰۰ تومان\n'
            'قیمت مصرف کننده: ۵۰/۰۰۰ تومان'
        )
        products = parse_message_products(json.dumps([{
            'name': title, 'brand': 'سون', 'variant': 'هلو', 'package_count': 36,
            'unit_price': 18500, 'consumer_price': 50000, 'currency': 'IRT',
            'confidence': 0.97,
        }], ensure_ascii=False), content, '@supplier')
        self.assertEqual(len(products), 7)
        product = next(row for row in products if row['variation_type'] == 'هلو')
        self.assertEqual(product['name'], title)
        self.assertEqual(product['variation_type'], 'هلو')
        self.assertEqual(product['volume'], '220 میل')
        self.assertEqual(product['package_count'], 36)
        self.assertEqual(product['sale_price'], 18500)
        self.assertEqual(product['consumer_price'], 50000)
        self.assertFalse(product['needs_review'])
        self.assertEqual(len({row['name'] for row in products}), 7)

    def test_package_label_with_count_before_colon_preserves_explicit_unit_and_box_prices(self):
        base = 'بلک ولف شیشه ای'
        title = base + ' طعم انار'
        content = (
            base + '\nتعداد در کارتن ۲۴ عدد\n'
            'قیمت هر باکس ۲۴: ۷۴۰٬۰۰۰ تومان\n'
            'دونه ای: ۳۰٬۸۳۳ تومان'
        )
        product = parse_message_products(json.dumps([{
            'name': title, 'variant': 'انار', 'package_count': 24,
            'package_price': 24, 'unit_price': 30833, 'sale_price': 740000,
            'currency': 'IRT', 'confidence': 0.96,
        }], ensure_ascii=False), content, '@supplier')[0]
        self.assertEqual(product['sale_price'], 30833)
        self.assertEqual(product['detected_price'], 30833)
        self.assertEqual(product['source_price_amount'], 30833)
        self.assertEqual(product['package_price'], 740000)
        self.assertEqual(product['package_count'], 24)
        self.assertFalse(product['needs_review'])

    def test_package_price_comes_from_source_when_model_confuses_box_count_for_amount(self):
        title = 'چای نمونه'
        content = (
            title + '\nدر باکس ۱۲تایی\n'
            'قیمت هر باکس ۱۲تایی: ۵۷۶٫۰۰۰ تومان\n'
            'دونه ای: ۴۸٫۰۰۰ تومان'
        )
        product = parse_message_products(json.dumps([{
            'name': title, 'package_count': 12, 'package_price': 12,
            'unit_price': 48000, 'currency': 'IRT', 'confidence': 0.96,
        }], ensure_ascii=False), content, '@supplier')[0]
        self.assertEqual(product['sale_price'], 48000)
        self.assertEqual(product['package_price'], 576000)
        self.assertEqual(product['package_count'], 12)
        self.assertFalse(product['needs_review'])

    def test_emoji_prefixed_latin_title_is_a_product_not_an_empty_listing(self):
        title = '🍄🌹🍁🐚: Big bear'
        content = (
            title + '\nدر باکس ۲۴تایی: ۷۴۰٫۰۰۰تومن\n'
            'دونه ای: ۳۰٫۸۳۳تومن\nدر ۵ طعم متفاوت'
        )
        session = FakeSession(json.dumps([{
            'name': title, 'package_count': 24, 'package_price': 24,
            'unit_price': 30833, 'currency': 'IRT', 'confidence': 0.96,
        }], ensure_ascii=False))
        with patch.dict(os.environ, {'GOOGLE_API_KEY': 'test-key'}, clear=True):
            products = extract_message_products(content, '@supplier', session=session)
        self.assertEqual(len(products), 1)
        self.assertEqual(products[0]['name'], title)
        self.assertEqual(products[0]['variation_type'], '')
        self.assertEqual(products[0]['package_count'], 24)
        self.assertEqual(products[0]['sale_price'], 30833)
        self.assertEqual(products[0]['package_price'], 740000)
        self.assertFalse(products[0]['needs_review'])
        prompt = session.call[1]['json']['contents'][0]['parts'][0]['text']
        self.assertIn('Emojis are decorative', prompt)

    def test_missing_optional_consumer_price_does_not_keep_confirmed_supplier_price_queued(self):
        title = 'بلک ولف شیشه ای طعم انار'
        content = 'بلک ولف شیشه ای\nدونه ای: ۲۳٬۰۰۰ تومان'
        product = parse_message_products(json.dumps([{
            'name': title, 'variant': 'انار', 'unit_price': 23000,
            'currency': 'IRT', 'confidence': 0.70, 'needs_review': True,
            'review_reason': 'consumer price missing',
        }], ensure_ascii=False), content, '@supplier')[0]
        self.assertEqual(product['sale_price'], 23000)
        self.assertIsNone(product['consumer_price'])
        self.assertEqual(product['confidence'], 0.95)
        self.assertFalse(product['needs_review'])
        self.assertEqual(product['review_reason'], '')

    def test_prompt_explains_source_association_and_optional_consumer_price(self):
        title = 'چای نمونه'
        session = FakeSession(json.dumps([{
            'name': title, 'unit_price': 1000, 'currency': 'IRT', 'confidence': 0.96,
        }], ensure_ascii=False))
        with patch.dict(os.environ, {'GOOGLE_API_KEY': 'test-key'}, clear=True):
            extract_message_products(title + '\nدونه ای: ۱٬۰۰۰ تومان', '@supplier', session=session)
        prompt = session.call[1]['json']['contents'][0]['parts'][0]['text']
        self.assertIn('No reference matching', prompt)
        self.assertIn('Consumer price is optional', prompt)

    def test_unit_and_consumer_labels_after_pack_count_are_scoped_to_product(self):
        title = 'تی بگ چای شهرزاد کاوردار'
        content = (
            title + ':\n\n✅درکارتن ۲۴تایی\n\n'
            '✅️دونه ای: ۱۲۰/۰۰۰تومن\n✅قیمت مصرف: ۲۰۰/۰۰۰تومن\n\nآدرس و خرید حضوری'
        )
        product = parse_message_products(json.dumps([{
            'name': title, 'unit_price': 120000, 'consumer_price': 200000,
            'package_count': 24, 'currency': 'IRT', 'confidence': 0.99,
        }], ensure_ascii=False), content, '@supplier')[0]
        self.assertEqual(product['sale_price'], 120000)
        self.assertEqual(product['consumer_price'], 200000)
        self.assertEqual(product['price_type'], 'unit')
        self.assertFalse(product['needs_review'])

    def test_inline_source_package_label_resolves_product_title_and_price_basis(self):
        title = 'محصول نمونه 6ع'
        product = parse_message_products(json.dumps([{
            'name': title, 'package_price': 60000, 'package_count': 6,
            'currency': 'IRT', 'confidence': 0.99,
        }], ensure_ascii=False), title + ' | قیمت باکس: ۶۰٬۰۰۰ تومان', '@supplier')[0]
        self.assertEqual(product['name'], title)
        self.assertEqual(product['sale_price'], 10000)
        self.assertEqual(product['package_price'], 60000)
        self.assertFalse(product['needs_review'])

    def test_unit_and_package_labels_match_their_amounts_and_drop_unlabeled_consumer_field(self):
        title = 'موکو کوکو با تیکه نارگیل'
        content = (
            title + ':\n\n✅در باکس ۲۴تایی\n\n'
            '✅️دونه ای: ۴۱/۰۰۰تومن\n✅قیمت باکس: ۹۸۴/۰۰۰تومن'
        )
        product = parse_message_products(json.dumps([{
            'name': title, 'unit_price': 41000, 'package_price': 984000,
            'consumer_price': 41000, 'package_count': 24,
            'currency': 'IRT', 'confidence': 0.99,
        }], ensure_ascii=False), content, '@supplier')[0]
        self.assertEqual(product['sale_price'], 41000)
        self.assertEqual(product['package_price'], 984000)
        self.assertIsNone(product['consumer_price'])
        self.assertFalse(product['needs_review'])

    def test_each_package_label_and_short_consumer_label_are_explicit(self):
        title = 'چای شهرزاد ۴۰۰گرمی'
        content = (
            title + ':\n✅در کارتن ۱۰تایی\n'
            '✅قیمت هر یک بسته: ۶۲۰/۰۰۰تومن\n✅قیمت مصرف: ۹۴۰/۰۰۰تومن'
        )
        product = parse_message_products(json.dumps([{
            'name': title, 'package_price': 620000, 'package_count': 10,
            'consumer_price': 940000, 'currency': 'IRT', 'confidence': 0.99,
        }], ensure_ascii=False), content, '@supplier')[0]
        self.assertEqual(product['sale_price'], 62000)
        self.assertEqual(product['package_price'], 620000)
        self.assertEqual(product['consumer_price'], 940000)
        self.assertFalse(product['needs_review'])

    def test_inline_stock_on_title_keeps_all_prices_in_the_same_offer(self):
        title = 'محصول نمونه'
        annotated = title + ' :❌(اتمام موجودی)'
        content = (annotated + '\n✅در کارتن۱۲ تایی\n✅️دونه ای: ۲۱۰/۰۰۰تومن\n'
                   '✅قیمت هر یک بسته : ۲/۵۲۰/۰۰۰تومن\n✅قیمت مصرف: ۲۶۰/۰۰۰تومن\n'
                   'آدرس و خرید حضوری\nشعبه ۲')
        for model_name in (title, annotated):
            with self.subTest(model_name=model_name):
                product = parse_message_products(json.dumps([{
                    'name':model_name,'unit_price':210000,'package_count':12,
                    'confidence':0.99,'needs_review':False,
                }], ensure_ascii=False), content, '@supplier')[0]
                self.assertEqual(product['name'], title)
                self.assertEqual(product['sale_price'], 210000)
                self.assertEqual(product['package_price'], 2520000)
                self.assertEqual(product['consumer_price'], 260000)
                self.assertEqual(product['package_count'], 12)
                self.assertEqual(product['stock_status'], 'Out of Stock')
                self.assertFalse(product['needs_review'])

    def test_generic_sale_label_does_not_prove_a_unit_price_for_packed_goods(self):
        cases = [
            ('نوشیدنی نمونه ۴ طعم موجود،۲۴ عددی', '۱۶۵۰/۰۰۰', '۱۰۰/۰۰۰', 1650000, 100000, 24),
            ('کاپوچینو ۲۰ عددی نمونه', '۸۰۰/۰۰۰', 'ندارد', 800000, None, 20),
        ]
        for title, amount, retail, raw, consumer, count in cases:
            with self.subTest(title=title):
                post = f'{title}\nقیمت فروش ما: {amount} تومان\nقیمت مصرف کننده: {retail}'
                result = parse_message_products(json.dumps([{
                    'name': title, 'variant': '۴ طعم', 'unit_price': raw, 'confidence': 0.99,
                }]), post, '@supplier')[0]
                self.assertEqual(result['detected_price'], raw)
                self.assertEqual(result['consumer_price'], consumer)
                self.assertEqual(result['package_count'], count)
                self.assertEqual(result['variation_type'], '')
                self.assertIsNone(result['sale_price'])
                self.assertTrue(result['price_missing'])
                self.assertTrue(result['needs_review'])

    def test_spelled_out_measurement_in_source_title_corrects_model(self):
        title = 'زعفران یک گرم بهمنان'
        product = parse_message_products(json.dumps([{
            'name': title, 'weight': '500 گرم', 'unit_price': 375000,
            'currency': 'IRT', 'confidence': 0.99,
        }], ensure_ascii=False), title + ':\nدونه ای: ۳۷۵/۰۰۰تومن', '@supplier')[0]
        self.assertEqual(product['weight'], '1 گرم')
        self.assertEqual(product['sale_price'], 375000)
        self.assertFalse(product['needs_review'])

    def test_single_unlabelled_consumer_field_is_supplier_sale_amount(self):
        title = 'محصول نمونه'
        product = parse_message_products(json.dumps([{
            'name': title, 'consumer_price': 50000,
            'currency': 'IRT', 'confidence': 0.99,
        }], ensure_ascii=False), title + '\n۵۰٬۰۰۰ تومان', '@supplier')[0]
        self.assertEqual(product['detected_price'], 50000)
        self.assertIsNone(product['consumer_price'])
        self.assertIsNone(product['sale_price'])
        self.assertTrue(product['price_missing'])
        self.assertEqual(product['price_type'], 'needs_review')
        self.assertTrue(product['needs_review'])

    def test_consumer_label_on_another_product_does_not_change_supplier_amount_role(self):
        title = 'محصول الف'
        content = (
            title + '\n۴۰٬۰۰۰ تومان\n'
            'محصول ب\nقیمت مصرف کننده: ۵۰٬۰۰۰ تومان'
        )
        product = parse_message_products(json.dumps([{
            'name': title, 'consumer_price': 40000,
            'currency': 'IRT', 'confidence': 0.99,
        }], ensure_ascii=False), content, '@supplier')[0]
        self.assertEqual(product['detected_price'], 40000)
        self.assertIsNone(product['consumer_price'])
        self.assertEqual(product['price_type'], 'needs_review')
        self.assertTrue(product['needs_review'])

    def test_same_consumer_amount_on_another_product_is_not_attributed(self):
        first, second = 'محصول الف', 'محصول ب'
        content = (
            first + '\nدونه ای: ۴۰٬۰۰۰ تومان\nقیمت مصرف: ۵۰٬۰۰۰ تومان\n'
            + second + '\nقیمت مصرف: ۴۰٬۰۰۰ تومان'
        )
        products = parse_message_products(json.dumps([
            {'name': first, 'unit_price': 40000, 'consumer_price': 40000,
             'currency': 'IRT', 'confidence': 0.99},
            {'name': second, 'consumer_price': 40000,
             'currency': 'IRT', 'confidence': 0.99},
        ], ensure_ascii=False), content, '@supplier')
        self.assertEqual(products[0]['consumer_price'], 50000)
        self.assertEqual(products[0]['sale_price'], 40000)
        self.assertEqual(products[1]['consumer_price'], 40000)

    def test_arabic_digits_are_parsed_and_missing_confidence_requires_review(self):
        title = 'تن ٢٤ عددی'
        product = parse_message_products(json.dumps([{
            'name': title, 'package_price': '٢٤٠٠٠', 'package_count': '٢٤',
        }], ensure_ascii=False), title + '\nقیمت باکس: ٢٤٠٠٠ تومان', '@supplier')[0]
        self.assertEqual(product['sale_price'], 1000)
        self.assertTrue(product['needs_review'])
        self.assertIn('low confidence', product['review_reason'])

    def test_measurements_are_recovered_from_title_and_title_is_kept_exact(self):
        title = 'آبلیمو دست چین1/2ل (304ف)6ع***'
        product = parse_message_products(json.dumps([{
            'name': title, 'package_price': 600000, 'package_count': 6,
            'currency': 'IRT', 'confidence': 0.99,
        }], ensure_ascii=False), title + '\nقیمت باکس: ۶۰۰٬۰۰۰ تومان', '@supplier')[0]
        self.assertEqual(product['name'], title)
        self.assertEqual(product['volume'], '1.2 لیتر')
        self.assertEqual(product['weight'], '')
        self.assertFalse(product['needs_review'])

    def test_peach_tetrapak_title_is_structured_without_treating_volume_as_price(self):
        title = 'آبمیوه تتراپک سون،۲۲۰ میلی لیتر طعم هلو'
        product = parse_message_products(json.dumps([{
            'name': title, 'brand': 'سون', 'variant': '', 'packaging': '',
            'sale_price': 220, 'consumer_price': None, 'unit_price': 220,
            'package_price': None, 'currency': 'IRT', 'confidence': 0.99,
        }], ensure_ascii=False), title, '@supplier')[0]
        self.assertEqual(product['name'], title)
        self.assertEqual(product['brand'], 'سون')
        self.assertEqual(product['variation_type'], 'هلو')
        self.assertEqual(product['volume'], '220 میل')
        self.assertEqual(product['packaging'], 'تتراپک')
        self.assertIsNone(product['sale_price'])
        self.assertTrue(product['price_missing'])
        self.assertIsNone(product['detected_price'])
        self.assertTrue(product['needs_review'])
        self.assertIn('supplier unit price is missing', product['review_reason'])

        priced = parse_message_products(json.dumps([{
            'name': title, 'unit_price': 220, 'currency': 'IRT', 'confidence': 0.99,
        }], ensure_ascii=False), title + '\nقیمت تکی: ۲۲۰ تومان', '@supplier')[0]
        self.assertEqual(priced['sale_price'], 220)
        self.assertEqual(priced['price_type'], 'unit')
        self.assertFalse(priced['needs_review'])

    def test_full_son_juice_post_recovers_labeled_prices_carton_count_and_flavors(self):
        title = 'آبمیوه تتراپک سون،۲۲۰ میلی لیتر'
        content = '''آبمیوه تتراپک سون،۲۲۰ میلی لیتر

طعم های: انبه ،آناناس،سیب موز،انار،آلبالو،پرتقال و هلو

تعداد در کارتن ۳۶ عدد

قیمت فروش ما : ۱۸/۵۰۰ تومان

قیمت مصرف کننده ۵۰/۰۰۰ تومان

ثبت سفارش از طريق لينك زير

👇👇👇👇👇👇👇👇👇👇👇

پاسخگو ۱👇
[https://wa.me/message/4TDVRFCKRSV3N1](https://wa.me/message/4TDVRFCKRSV3N1)

پاسخگو۲👇
[https://wa.me/message/GJFXKCGPRLGRL1](https://wa.me/message/GJFXKCGPRLGRL1)

آدرس :تهران میدان محمدیه ( اعدام )اول خیابان خیام جنوبی پاساژ برلیان طبقه همکف پلاک۲۱
۰۲۱-۵۵۸۱۵۷۳۲—۰۲۱-۵۵۸۱۵۷۳۳'''
        # Simulate the failure mode: Gemini returns the title but misses all of the
        # obvious labeled values and says it cannot determine the supplier price.
        products = parse_message_products(json.dumps([{
            'name': title, 'brand': 'سون', 'confidence': 0.6,
            'needs_review': True, 'review_reason': 'supplier unit price is missing',
        }], ensure_ascii=False), content, '@supplier')

        self.assertEqual(len(products), 7)
        self.assertEqual([p['variation_type'] for p in products], [
            'انبه', 'آناناس', 'سیب موز', 'انار', 'آلبالو', 'پرتقال', 'هلو',
        ])
        for product in products:
            with self.subTest(variant=product['variation_type']):
                self.assertEqual(product['name'], title + ' طعم ' + product['variation_type'])
                self.assertEqual(product['brand'], 'سون')
                self.assertEqual(product['sale_price'], 18500)
                self.assertEqual(product['consumer_price'], 50000)
                self.assertEqual(product['actual_price'], 50000)
                self.assertEqual(product['price_type'], 'unit')
                self.assertEqual(product['detected_price'], 18500)
                self.assertEqual(product['source_price_amount'], 18500)
                self.assertEqual(product['package_count'], 36)
                self.assertEqual(product['volume'], '220 میل')
                self.assertEqual(product['packaging'], 'تتراپک')
                self.assertFalse(product['needs_review'])
                self.assertGreaterEqual(product['confidence'], 0.85)

        # Re-extraction stages owner-review offers; verify every flavor retains
        # the same recovered prices and carton count in the durable offer shape.
        store = MemoryStore()
        imported = import_product_data(store, {
            'id': 'son-juice-message', 'batch_id': 'son-juice-batch',
            'channel_username': '@supplier', 'content': content,
        }, prepared_products=products, stage_for_review=True)
        _, offers = _records(store.read('Offers'))
        self.assertEqual(imported['products_found'], 7)
        self.assertEqual([offer['Variation Type'] for offer in offers], [
            'انبه', 'آناناس', 'سیب موز', 'انار', 'آلبالو', 'پرتقال', 'هلو',
        ])
        self.assertTrue(all(offer['Sale Price'] == 18500 for offer in offers))
        self.assertTrue(all(offer['Consumer Price'] == 50000 for offer in offers))
        self.assertTrue(all(offer['Package Count'] == 36 for offer in offers))

    def test_per_kilo_labels_and_source_backed_measurements_are_preserved(self):
        examples = (
            ('برنج ایرانی', 'کیسه های ۱۰ کیلوگرمی', 'کیلویی', 450000, '10 کیلوگرم'),
            ('لواشک پذیرایی به بین', 'بسته های یک کیلویی', 'هر کیلو', 250000, '1 کیلوگرم'),
        )
        for title, package_line, label, price, weight in examples:
            with self.subTest(title=title, label=label):
                content = f'{title}\n{package_line}\nقیمت فروش ما: {label} {price:,} تومان'
                product = parse_message_products(json.dumps([{
                    'name': f'{title}\n\n{package_line}', 'unit_price': price,
                    'currency': 'IRT', 'confidence': 0.99,
                }], ensure_ascii=False), content, '@supplier')[0]
                self.assertEqual(product['name'], title)
                self.assertEqual(product['weight'], weight)
                self.assertEqual(product['sale_price'], price)
                self.assertEqual(product['price_type'], 'unit')
                self.assertFalse(product['needs_review'])

    def test_quality_packaging_and_price_lines_do_not_become_product_name(self):
        title = 'برنج طارم هاشمی مازندارن'
        content = (
            f'{title}\nدرجه کیفی عالی\nکیسه های ۱۰ کیلوگرمی\n'
            'قیمت فروش ما : کیلویی۴۵۰/۰۰۰ تومان'
        )
        product = parse_message_products(json.dumps([{
            'name': content, 'unit_price': 450000, 'currency': 'IRT', 'confidence': 0.99,
        }], ensure_ascii=False), content, '@supplier')[0]
        self.assertEqual(product['name'], title)
        self.assertEqual(product['weight'], '10 کیلوگرم')
        self.assertEqual(product['sale_price'], 450000)
        self.assertEqual(product['price_type'], 'unit')
        self.assertFalse(product['needs_review'])

    def test_unlabeled_amount_does_not_gain_per_kilo_basis_from_pack_size(self):
        title = 'برنج ایرانی'
        content = f'{title}\nکیسه های ۱۰ کیلوگرمی\n۴۵۰٬۰۰۰ تومان'
        product = parse_message_products(json.dumps([{
            'name': f'{title}\nکیسه های ۱۰ کیلوگرمی', 'unit_price': 450000,
            'currency': 'IRT', 'confidence': 0.99,
        }], ensure_ascii=False), content, '@supplier')[0]
        self.assertEqual(product['price_type'], 'needs_review')
        self.assertIsNone(product['sale_price'])
        self.assertTrue(product['price_missing'])
        self.assertTrue(product['needs_review'])

    def test_explicit_source_measurement_corrects_model_value_without_review(self):
        title = 'آبلیمو مجید کوچک180گ(138ف)20ع***'
        product = parse_message_products(json.dumps([{
            'name': title, 'weight': '500 گرم',
            'package_price': 600000, 'package_count': 20,
            'currency': 'IRT', 'confidence': 0.99,
        }], ensure_ascii=False), title + '\nقیمت باکس: ۶۰۰٬۰۰۰ تومان', '@supplier')[0]
        self.assertEqual(product['name'], title)
        self.assertEqual(product['weight'], '180 گرم')
        self.assertEqual(product['volume'], '')
        self.assertFalse(product['needs_review'])

    def test_unique_source_title_discards_model_measurement_absent_from_source(self):
        title = 'آبمیوه نمونه ۲۴۰میل'
        product = parse_message_products(json.dumps([{
            'name': title, 'volume': '500 میلی‌لیتر', 'weight': '200 گرم',
            'unit_price': 50000, 'currency': 'IRT', 'confidence': 0.99,
        }], ensure_ascii=False), title + '\nقیمت تکی: ۵۰٬۰۰۰ تومان', '@supplier')[0]
        self.assertEqual(product['volume'], '240 میل')
        self.assertEqual(product['weight'], '')
        self.assertFalse(product['needs_review'])

    def test_explicit_piece_count_corrects_model_count_before_unit_price_calculation(self):
        title = 'آبلیمو دست چین1/2ل (304ف)6ع***'
        product = parse_message_products(json.dumps([{
            'name': title, 'volume': '0.5 لیتر', 'package_price': 600000,
            'package_count': 24, 'currency': 'IRT', 'confidence': 0.99,
        }], ensure_ascii=False), title + '\nقیمت باکس: ۶۰۰٬۰۰۰ تومان', '@supplier')[0]
        self.assertEqual(product['volume'], '1.2 لیتر')
        self.assertEqual(product['package_count'], 6)
        self.assertEqual(product['sale_price'], 100000)
        self.assertFalse(product['needs_review'])

    def test_explicit_piece_count_fills_a_missing_model_count(self):
        title = 'آبلیمو مجید کوچک180گ(138ف)20ع***'
        product = parse_message_products(json.dumps([{
            'name': title, 'package_price': 600000,
            'currency': 'IRT', 'confidence': 0.99,
        }], ensure_ascii=False), title + '\nقیمت باکس: ۶۰۰٬۰۰۰ تومان', '@supplier')[0]
        self.assertEqual(product['package_count'], 20)
        self.assertEqual(product['sale_price'], 30000)
        self.assertFalse(product['needs_review'])

    def test_source_count_survives_offer_and_product_projection(self):
        title = 'آبلیمو دست چین1/2ل (304ف)6ع***'
        generated = parse_message_products(json.dumps([{
            'name': title, 'package_price': 600000, 'package_count': 24,
            'currency': 'IRT', 'confidence': 0.99,
        }], ensure_ascii=False), title + '\nقیمت باکس: ۶۰۰٬۰۰۰ تومان', '@supplier')
        store = MemoryStore()
        with patch.dict(os.environ, {'EXTRACTION_MODE': 'ai'}, clear=True):
            with patch('catalog.sync.extract_message_products', return_value=generated):
                result = import_product_data(store, {
                    'id': 'msg-count', 'batch_id': 'batch-count',
                    'content': title + '\nقیمت باکس: ۶۰۰٬۰۰۰ تومان',
                    'channel_username': '@supplier', 'channel': 'telegram',
                })
        self.assertTrue(result['success'])
        _, offers = _records(store.read('Offers'))
        _, products = _records(store.read('Products'))
        self.assertEqual(offers[0]['Package Count'], 6)
        self.assertEqual(offers[0]['Sale Price'], 100000)
        self.assertEqual(products[0]['Package Count'], 6)
        self.assertEqual(products[0]['Sale Price'], 100000)

    def test_ai_measurement_without_source_title_evidence_stays_in_review(self):
        product = parse_message_products(json.dumps([{
            'name': 'محصول', 'volume': '500 میلی‌لیتر', 'unit_price': 50000,
            'currency': 'IRT', 'confidence': 0.99,
        }], ensure_ascii=False), 'نام دیگر\nقیمت تکی: ۵۰٬۰۰۰ تومان', '@supplier')[0]
        self.assertTrue(product['needs_review'])
        self.assertIn('does not match an explicit measurement', product['review_reason'])

    def test_unique_source_title_restores_size_omitted_by_gemini(self):
        title = 'آبلیمو دست چین1/2ل (304ف)6ع***'
        product = parse_message_products(json.dumps([{
            'name': 'آبلیمو دست چین', 'package_price': 600000,
            'package_count': 6, 'currency': 'IRT', 'confidence': 0.99,
        }], ensure_ascii=False), title + '\nقیمت باکس: ۶۰۰٬۰۰۰ تومان', '@supplier')[0]
        self.assertEqual(product['name'], title)
        self.assertEqual(product['volume'], '1.2 لیتر')
        self.assertFalse(product['needs_review'])

    def test_ambiguous_source_titles_are_not_used_to_guess_a_measurement(self):
        content = 'آبلیمو دست چین1/2ل\nآبلیمو دست چین1ل'
        product = parse_message_products(json.dumps([{
            'name': 'آبلیمو دست چین', 'package_price': 600000,
            'package_count': 6, 'currency': 'IRT', 'confidence': 0.99,
        }], ensure_ascii=False), content, '@supplier')[0]
        self.assertEqual(product['name'], 'آبلیمو دست چین')
        self.assertEqual(product['volume'], '')
        self.assertTrue(product['needs_review'])
        self.assertIn('multiple source lines', product['review_reason'])

    def test_api_prompt_specifies_compact_measurement_and_full_title_rules(self):
        session = FakeSession(json.dumps([{
            'name': 'آب 1/2ل', 'package_price': 24000, 'package_count': 6,
            'currency': 'IRT', 'confidence': 0.99,
        }], ensure_ascii=False))
        with patch.dict(os.environ, {'GOOGLE_API_KEY': 'test-key'}, clear=True):
            extract_message_products('supplier post', '@supplier', session=session)
        prompt = session.call[1]['json']['contents'][0]['parts'][0]['text']
        self.assertIn('exactly as written', prompt.replace('\n', ' '))
        self.assertIn('`180گ` is 180 grams', prompt)
        self.assertIn('`1/2ل` is 1.2 liters', prompt)
        config = session.call[1]['json']['generationConfig']
        schema = config['responseSchema']
        self.assertEqual(schema['type'], 'ARRAY')
        self.assertEqual(schema['items']['properties']['package_count']['type'], 'INTEGER')
        self.assertNotIn('available_quantity', schema['items']['properties'])

    def test_distinct_size_price_blocks_keep_each_price_count_and_volume(self):
        base = 'نوشيدنى آلوورا بر پايه عسل'
        source = (
            base + '\n'
            '۱/۵ لیتر تعداد ۶ عددی\n'
            'قیمت فروش ما: ۱۰۵/۰۰۰ تومان\nقیمت مصرف کننده: ۱۵۰/۰۰۰ تومان\n'
            '۵۰۰ میل تعداد ۲۰ عددی\n'
            'قیمت فروش ما: ۶۰/۰۰۰ تومان\nقیمت مصرف کننده: ۹۰/۰۰۰ تومان\n'
            '۲۵۰ میل تعداد ۲۴ عددی\n'
            'قیمت فروش ما: ۵۰/۰۰۰ تومان\nقیمت مصرف کننده: ۷۰/۰۰۰ تومان'
        )
        generated = []
        for volume, count, sale, consumer in (
            ('1.5 لیتر', 6, 105000, 150000),
            ('500 میل', 20, 60000, 90000),
            ('250 میل', 24, 50000, 70000),
        ):
            generated.append({
                'name':base,'volume':volume,'package_count':count,
                'unit_price':sale,'sale_price':sale,'consumer_price':consumer,
                'price_type':'unit','currency':'IRT','confidence':0.99,
            })
        session = FakeSession(json.dumps(generated, ensure_ascii=False))
        with patch.dict(os.environ, {'GOOGLE_API_KEY':'test-key'}, clear=True):
            products = extract_message_products(source,'@supplier',session=session)
        self.assertEqual(len(products),3)
        self.assertEqual([(p['volume'],p['package_count'],p['sale_price'],p['actual_price'])
            for p in products], [
                ('1.5 لیتر',6,105000,150000),
                ('500 میل',20,60000,90000),
                ('250 میل',24,50000,70000),
            ])
        self.assertTrue(all(not product['needs_review'] for product in products))
        prompt = session.call[1]['json']['contents'][0]['parts'][0]['text']
        self.assertIn('never skip a middle size or its prices', prompt)

        mismatched = dict(generated[2], volume='330 میل')
        mismatch_session = FakeSession(json.dumps([mismatched], ensure_ascii=False))
        with patch.dict(os.environ, {'GOOGLE_API_KEY':'test-key'}, clear=True):
            mismatch = extract_message_products(source,'@supplier',session=mismatch_session)[0]
        self.assertEqual(mismatch['volume'],'')
        self.assertTrue(mismatch['needs_review'])
        self.assertIn('not tied to its own labeled source price block', mismatch['review_reason'])

    def test_normal_zero_or_small_discount_does_not_require_review(self):
        headers = ['Product Name', 'Sale Price']
        for sale, consumer in ((100, 100), (99, 100), (95, 100)):
            with self.subTest(sale=sale, consumer=consumer):
                qa = quality_check({
                    'name': 'محصول نمونه', 'sale_price': sale,
                    'actual_price': consumer, 'confidence': 0.99,
                }, [], headers)
                self.assertFalse(qa['requires_review'])

    def test_sale_price_above_consumer_price_still_requires_review(self):
        qa = quality_check({
            'name': 'محصول نمونه', 'sale_price': 120,
            'actual_price': 100, 'confidence': 0.99,
        }, [], ['Product Name', 'Sale Price'])
        self.assertTrue(qa['requires_review'])
        self.assertIn('Unusual discount', qa['reason'])

    def test_source_repairs_omitted_prices_count_and_currency_in_one_call(self):
        title = 'چای نمونه'
        source = (title + '\n✅ تعداد داخل هر کارتن: ۱۲ عدد\n🔸🔸🔸\n'
                  'قيمت فروش ما هر كارتن: ۱۲۰/۰۰۰تومن | '
                  'قیمت مصرف کننده هر کارتن: ۱۸۰/۰۰۰تومن')
        item = {'name': title, 'currency': 'IRR', 'confidence': 0.60,
                'needs_review': True, 'review_reason': 'supplier price role is unclear'}
        session = SequenceSession([json.dumps([item], ensure_ascii=False)])
        product = extract_message_products(source, '@supplier', api_key='synthetic', session=session)[0]
        self.assertEqual(len(session.calls), 1)
        self.assertEqual((product['package_count'], product['package_price'], product['sale_price']),
                         (12, 120000, 10000))
        self.assertEqual((product['consumer_price'], product['double_pack_consumer_price']),
                         (15000, 180000))
        self.assertEqual(product['currency'], 'IRT')
        self.assertFalse(product['needs_review'])

    def test_consumer_per_unit_label_does_not_supply_a_supplier_price(self):
        title = 'چای نمونه'
        product = parse_message_products(json.dumps([{'name': title, 'confidence': 0.99}]),
            title + '\nقیمت مصرف کننده هر عدد: ۱۵٬۰۰۰ تومان', '@supplier')[0]
        self.assertEqual(product['consumer_price'], 15000)
        self.assertIsNone(product['sale_price'])
        self.assertTrue(product['price_missing'])
        self.assertTrue(product['needs_review'])

    def test_source_recovers_omitted_middle_size_and_prices_without_second_request(self):
        title = 'نوشیدنی نمونه'
        source = (title + '\n۱/۵ لیتر تعداد ۶ عددی\nقیمت واحد: ۱۰۵/۰۰۰ تومان\n'
                  '۵۰۰ میل تعداد ۲۰ عددی\nقیمت واحد: ۶۰/۰۰۰ تومان\n'
                  '۲۵۰ میل تعداد ۲۴ عددی\nقیمت واحد: ۵۰/۰۰۰ تومان')
        items = [{'name': title, 'volume': size, 'confidence': 0.99} for size in ('1.5 لیتر', '250 میل')]
        session = SequenceSession([json.dumps(items, ensure_ascii=False)])
        products = extract_message_products(source, '@supplier', api_key='synthetic', session=session)
        self.assertEqual(len(session.calls), 1)
        self.assertEqual({(p['volume'], p['package_count'], p['sale_price']) for p in products},
                         {('1.5 لیتر', 6, 105000), ('500 میل', 20, 60000), ('250 میل', 24, 50000)})

    def test_complete_size_blocks_survive_a_title_only_model_result(self):
        title = 'نوشیدنی نمونه'
        source = (title + '\n۵۰۰ میل تعداد ۲۰ عددی\nقیمت واحد: ۶۰/۰۰۰ تومان\n'
                  '۲۵۰ میل تعداد ۲۴ عددی\nقیمت واحد: ۵۰/۰۰۰ تومان')
        raw = json.dumps([{'name': title, 'confidence': 0.99}])
        products = parse_message_products(raw, source, '@supplier')
        self.assertEqual([(p['volume'], p['package_count'], p['sale_price']) for p in products],
                         [('500 میل', 20, 60000), ('250 میل', 24, 50000)])
        other_title = source.replace('۲۵۰ میل', 'کالای دیگر ۲۳۰\n۲۵۰ میل')
        self.assertEqual(len(parse_message_products(raw, other_title, '@supplier')), 1)

    def test_empty_response_with_labeled_price_is_retried_without_silent_drop(self):
        title = 'چای نمونه'
        source = title + '\nقیمت واحد: ۱۵٬۰۰۰ تومان'
        item = {'name': title, 'confidence': 0.99}
        session = SequenceSession(['[]', json.dumps([item])])
        products = extract_message_products(source, '@supplier', api_key='synthetic', session=session)
        self.assertEqual(products[0]['sale_price'], 15000)
        self.assertEqual(len(session.calls), 2)
        with self.assertRaisesRegex(GeminiError, 'no products from a post with labeled prices'):
            extract_message_products(source, '@supplier', api_key='synthetic',
                                     session=SequenceSession(['[]', '[]']))

    def test_source_price_range_stays_in_review_even_when_model_picks_one_end(self):
        title = 'چای نمونه'
        item = {'name': title, 'unit_price': 15000, 'confidence': 0.99}
        product = parse_message_products(json.dumps([item]),
            title + '\nقیمت واحد: ۱۵٬۰۰۰ تا ۲۰٬۰۰۰ تومان', '@supplier')[0]
        self.assertIsNone(product['sale_price'])
        self.assertTrue(product['price_missing'])
        self.assertTrue(product['needs_review'])

    def test_bad_output_is_rejected_without_partial_products(self):
        with self.assertRaises(GeminiError):
            parse_message_products('[{"name":"ok"}, null]', 'post', '@supplier')

    def test_import_preserves_ai_review_reason(self):
        generated = [{
            'name': 'چای', 'sale_price': 10000, 'price': 10000,
            'actual_price': None, 'consumer_price': None, 'price_type': 'unit',
            'currency': 'IRT', 'packaging': '', 'category': 'grocery',
            'variation_type': '', 'description': 'supplier post',
            'stock_status': 'Unknown', 'confidence': 0.96,
            'extraction_confidence': 0.96, 'needs_review': True,
            'review_reason': 'model marked product unclear',
        }]
        store = MemoryStore()
        with patch.dict(os.environ, {'EXTRACTION_MODE': 'ai'}, clear=True):
            with patch('catalog.sync.extract_message_products', return_value=generated):
                result = import_product_data(store, {
                    'id': 'm1', 'batch_id': 'b1', 'content': 'supplier post',
                    'channel_username': '@supplier', 'channel': 'telegram',
                })
        self.assertTrue(result['success'])
        offers = store.read('Offers')
        self.assertEqual(offers[1][offers[0].index('Status')], 'needs_review')
        self.assertIn('model marked product unclear', offers[1][offers[0].index('Review Reason')])

    def test_gemini_error_does_not_fall_back_to_regex(self):
        store = MemoryStore()
        with patch.dict(os.environ, {'EXTRACTION_MODE': 'ai'}, clear=True):
            with patch('catalog.sync.extract_message_products', side_effect=GeminiError('offline')):
                result = import_product_data(store, {
                    'id': 'm2', 'batch_id': 'b2', 'content': 'supplier post',
                    'channel_username': '@supplier', 'channel': 'telegram',
                })
        self.assertFalse(result['success'])
        self.assertEqual(result['error'], 'GeminiError')

    def test_message_retry_reuses_extraction_without_second_api_call(self):
        generated = [{
            'name': 'چای', 'sale_price': 10000, 'price': 10000,
            'actual_price': None, 'consumer_price': None, 'price_type': 'unit',
            'currency': 'IRT', 'packaging': '', 'category': 'grocery',
            'variation_type': '', 'description': 'supplier post',
            'stock_status': 'Unknown', 'confidence': 0.96,
            'extraction_confidence': 0.96, 'needs_review': False,
        }]
        store = FlakyOffersStore()
        with patch.dict(os.environ, {'EXTRACTION_MODE': 'ai'}, clear=True):
            with patch('catalog.sync.extract_message_products', return_value=generated) as ai:
                result = _process_batch_products(store, 'b3', [{
                    'id': 'm3', 'content': 'supplier post',
                    'channel_username': '@supplier', 'channel': 'telegram',
                }])
        self.assertEqual(result['status'], 'success')
        ai.assert_called_once_with('supplier post', '@supplier')



class VariantV1ExtractionTests(unittest.TestCase):
    def parse(self, content, item):
        return parse_message_products(
            json.dumps([item], ensure_ascii=False), content, '@supplier')

    def test_prompt_and_schema_use_variant_v1_keys_exactly(self):
        session = FakeSession(json.dumps([{
            'name': 'چای نمونه', 'unit_price': 1000, 'confidence': 0.96,
        }], ensure_ascii=False))
        with patch.dict(os.environ, {'GOOGLE_API_KEY': 'test-key'}, clear=True):
            extract_message_products(
                'چای نمونه\nدونه ای: ۱٬۰۰۰ تومان', '@supplier', session=session)
        prompt = session.call[1]['json']['contents'][0]['parts'][0]['text']
        for key in ('base_name', 'variant_kind', 'variant_label', 'price_scope',
                    'consumer_price_scope', 'stock_scope', 'variant_list_complete',
                    'unnamed_variant_count', 'assortment_mixed'):
            self.assertIn(key, prompt)
        self.assertNotIn('category, variant, currency', prompt)
        schema = session.call[1]['json']['generationConfig']['responseSchema']
        properties = schema['items']['properties']
        self.assertNotIn('variant', properties)
        self.assertEqual(properties['variant_list_complete']['type'], 'BOOLEAN')
        self.assertEqual(properties['unnamed_variant_count']['type'], 'INTEGER')

    def test_parser_aliases_variant_variation_type_and_title(self):
        content = 'آبمیوه سون\nقیمت واحد: ۱۸٬۵۰۰ تومان'
        for item in (
                {'title': 'آبمیوه سون طعم انبه', 'variant': 'انبه', 'confidence': 0.98},
                {'name': 'آبمیوه سون طعم انبه', 'variation_type': 'انبه', 'confidence': 0.98},
                {'name': 'آبمیوه سون طعم انبه', 'variant_label': 'انبه',
                 'variant_kind': 'مزه', 'base_name': 'آبمیوه سون', 'confidence': 0.98}):
            with self.subTest(item=item):
                product = self.parse(content, item)[0]
                self.assertEqual(product['variant_label'], 'انبه')
                self.assertEqual(product['variant_kind'], 'طعم')
                self.assertEqual(product['base_name'], 'آبمیوه سون')

    def test_shared_variant_and_subset_price_scopes_are_recorded(self):
        shared = self.parse(
            'آبمیوه سون\nطعم‌ها: انبه،هلو\nقیمت فروش ما: ۱۸/۵۰۰ تومان\n'
            'قیمت مصرف کننده: ۵۰/۰۰۰ تومان',
            {'name': 'آبمیوه سون', 'variant_label': 'انبه', 'confidence': 0.98})
        self.assertEqual([p['price_scope'] for p in shared], ['shared', 'shared'])
        self.assertEqual([p['consumer_price_scope'] for p in shared], ['shared', 'shared'])
        self.assertEqual([p['base_name'] for p in shared], ['آبمیوه سون', 'آبمیوه سون'])

        scoped = self.parse(
            'آبمیوه سون\nطعم‌ها: انبه،هلو،آناناس\n'
            'انبه و هلو قیمت فروش ما: ۱۸/۵۰۰ تومان\n'
            'آناناس قیمت فروش ما: ۲۰/۰۰۰ تومان',
            {'name': 'آبمیوه سون', 'variant_label': 'انبه', 'confidence': 0.98})
        self.assertEqual([p['price_scope'] for p in scoped],
                         ['subset', 'subset', 'variant'])
        self.assertEqual([p['sale_price'] for p in scoped], [18500, 18500, 20000])

    def test_ambiguous_price_layout_is_unknown_and_needs_review(self):
        products = self.parse(
            'آبمیوه سون\nطعم‌ها: انبه،هلو\n۱۸/۵۰۰ تومان\n۲۰/۰۰۰ تومان',
            {'name': 'آبمیوه سون', 'variant_label': 'انبه',
             'sale_price': 18500, 'confidence': 0.98})
        self.assertEqual([p['price_scope'] for p in products], ['unknown', 'unknown'])
        self.assertTrue(all(p['needs_review'] for p in products))
        self.assertTrue(all('variant price scope is ambiguous' in p['review_reason']
                            for p in products))

    def test_theme_and_flavour_kind_normalization_keeps_title_wording(self):
        themed = self.parse(
            'دفتر نمونه\nتم‌ها: گل،ماشین\nقیمت واحد: ۱۰/۰۰۰ تومان',
            {'name': 'دفتر نمونه', 'variant_label': 'گل', 'confidence': 0.98})
        self.assertEqual([p['name'] for p in themed],
                         ['دفتر نمونه تم گل', 'دفتر نمونه تم ماشین'])
        self.assertEqual([p['variant_kind'] for p in themed], ['طرح', 'طرح'])

        flavoured = self.parse(
            'آبمیوه سون\nمزه‌ها: انبه،هلو\nقیمت واحد: ۱۰/۰۰۰ تومان',
            {'name': 'آبمیوه سون', 'variant_label': 'انبه', 'confidence': 0.98})
        self.assertEqual([p['name'] for p in flavoured],
                         ['آبمیوه سون مزه انبه', 'آبمیوه سون مزه هلو'])
        self.assertEqual([p['variant_kind'] for p in flavoured], ['طعم', 'طعم'])

    def test_mixed_assortment_suppresses_expansion(self):
        products = self.parse(
            'آدامس کیکس مکس\nطعم‌ها: انبه،هلو\nدر ۴ طعم جور\n'
            'قیمت فروش ما: ۱۰/۰۰۰ تومان',
            {'name': 'آدامس کیکس مکس', 'variant_label': 'انبه', 'confidence': 0.98})
        self.assertEqual(len(products), 1)
        self.assertTrue(products[0]['assortment_mixed'])
        self.assertEqual(products[0]['variant_label'], '')
        self.assertEqual(products[0]['unnamed_variant_count'], 2)
        self.assertFalse(products[0]['variant_list_complete'])

    def test_unnamed_count_and_named_subset_of_stated_count(self):
        unnamed = self.parse(
            'کیکس مکس شیشه در ۶ طعم\nقیمت فروش ما: ۱۰/۰۰۰ تومان',
            {'name': 'کیکس مکس شیشه در ۶ طعم', 'confidence': 0.98})[0]
        self.assertEqual(unnamed['variant_label'], '')
        self.assertEqual(unnamed['variant_kind'], 'طعم')
        self.assertEqual(unnamed['unnamed_variant_count'], 6)
        self.assertFalse(unnamed['variant_list_complete'])
        self.assertEqual(unnamed['base_name'], 'کیکس مکس شیشه')

        partial = self.parse(
            'آبمیوه سون در ۶ طعم\nطعم‌ها: انبه،هلو\nقیمت فروش ما: ۱۸/۵۰۰ تومان',
            {'name': 'آبمیوه سون در ۶ طعم', 'variant_label': 'انبه', 'confidence': 0.98})
        self.assertEqual([p['unnamed_variant_count'] for p in partial], [4, 4])
        self.assertTrue(all(not p['variant_list_complete'] for p in partial))

    def test_only_one_flavour_available_scopes_stock_per_variant(self):
        products = self.parse(
            'آبمیوه سون\nطعم‌ها: انبه،هلو،انار\nفقط طعم انار موجود هستش\n'
            'قیمت فروش ما: ۱۸/۵۰۰ تومان',
            {'name': 'آبمیوه سون', 'variant_label': 'انبه',
             'unit_price': 18500, 'stock_status': 'In Stock', 'confidence': 0.98})
        self.assertEqual([(p['variant_label'], p['stock_status'], p['stock_scope'])
                          for p in products],
                         [('انبه', 'Out of Stock', 'variant'),
                          ('هلو', 'Out of Stock', 'variant'),
                          ('انار', 'Available', 'variant')])

    def test_omitted_variant_does_not_inherit_prototype_stock(self):
        products = self.parse(
            'آبمیوه سون\nطعم‌ها: انبه،هلو\nقیمت فروش ما: ۱۸/۵۰۰ تومان',
            {'name': 'آبمیوه سون', 'variant_label': 'انبه',
             'unit_price': 18500, 'stock_status': 'In Stock', 'confidence': 0.98})
        by_label = {p['variant_label']: p for p in products}
        self.assertEqual(by_label['هلو']['stock_status'], 'Unknown')
        self.assertEqual(by_label['هلو']['stock_scope'], 'unknown')

        shared = self.parse(
            'آبمیوه سون\nطعم‌ها: انبه،هلو\nهمه موجود\nقیمت فروش ما: ۱۸/۵۰۰ تومان',
            {'name': 'آبمیوه سون', 'variant_label': 'انبه',
             'unit_price': 18500, 'confidence': 0.98})
        self.assertEqual([(p['stock_status'], p['stock_scope']) for p in shared],
                         [('Available', 'shared'), ('Available', 'shared')])


    def test_separate_sibling_records_get_variant_price_scope(self):
        content = ('چای شهرزاد فلزی\nعطری قیمت فروش ما: ۷۸۰/۰۰۰ تومان\n'
                   'ساده قیمت فروش ما: ۶۸۰/۰۰۰ تومان\n'
                   'قیمت مصرف کننده: ۹۰۰/۰۰۰ تومان')
        items = [
            {'name': 'چای شهرزاد فلزی نوع عطری', 'base_name': 'چای شهرزاد فلزی',
             'variant_kind': 'نوع', 'variant_label': 'عطری',
             'unit_price': 780000, 'confidence': 0.98},
            {'name': 'چای شهرزاد فلزی نوع ساده', 'base_name': 'چای شهرزاد فلزی',
             'variant_kind': 'نوع', 'variant_label': 'ساده',
             'unit_price': 680000, 'confidence': 0.98},
        ]
        products = parse_message_products(
            json.dumps(items, ensure_ascii=False), content, '@supplier')
        self.assertEqual([p['price_scope'] for p in products], ['variant', 'variant'])
        self.assertEqual([p['consumer_price_scope'] for p in products],
                         ['shared', 'shared'])
        self.assertEqual([p['base_name'] for p in products],
                         ['چای شهرزاد فلزی', 'چای شهرزاد فلزی'])

    def test_size_blocks_stamp_size_kind_without_changing_title(self):
        products = self.parse(
            'نوشیدنی آلوورا\n۱/۵ لیتر تعداد ۶ عددی\n'
            'قیمت فروش ما: ۱۰۵/۰۰۰ تومان\nقیمت مصرف کننده: ۱۵۰/۰۰۰ تومان\n'
            '۵۰۰ میل تعداد ۲۰ عددی\n'
            'قیمت فروش ما: ۶۰/۰۰۰ تومان\nقیمت مصرف کننده: ۹۰/۰۰۰ تومان',
            {'name': 'نوشیدنی آلوورا', 'confidence': 0.99})
        self.assertEqual([p['name'] for p in products],
                         ['نوشیدنی آلوورا', 'نوشیدنی آلوورا'])
        self.assertEqual([p['variation_type'] for p in products], ['', ''])
        self.assertEqual([p['variant_kind'] for p in products], ['سایز', 'سایز'])
        self.assertEqual([p['variant_label'] for p in products], ['1.5 لیتر', '500 میل'])
        self.assertEqual([p['base_name'] for p in products],
                         ['نوشیدنی آلوورا', 'نوشیدنی آلوورا'])
        self.assertEqual([p['price_scope'] for p in products], ['variant', 'variant'])
        self.assertEqual([p['consumer_price_scope'] for p in products],
                         ['variant', 'variant'])


if __name__ == '__main__':
    unittest.main()
