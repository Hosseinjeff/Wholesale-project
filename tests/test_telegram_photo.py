"""Supplier-post photo fetch for the WP-media thumbnail fix (2026-12-01).

WordPress cannot fetch t.me itself (staging blocks outbound HTTP except
the bridge host) and /media/file/<id> cannot serve these photos (Telegram
file_ids are per-bot; these came from the supplier-channel harvest). The
host fetches the post's embed page, extracts the photo URL, downloads the
bytes and returns them base64 (POST /pipeline/telegram-photo); WordPress
stores them once in its media library.

Route probe (2026-12-01, Main chat): host telegram-fetch returns real
post text (HTTP 200); WP-direct is dead by staging policy; the host had
no photo handling at all before this module. Run:
python3 -m unittest tests.test_telegram_photo -v
from the host-tree root. No network, no keys, no live services.
"""
import base64
import unittest

from catalog.telegram_photo import (
    extract_telegram_photo_url,
    fetch_telegram_photo,
    photo_bytes_extension,
)

JPEG = b"\xff\xd8\xff\xe0" + b"\x01" * 2000
PNG = b"\x89PNG\r\n\x1a\n" + b"\x02" * 2000
WEBP = b"RIFF" + b"\x00\x00\x00\x00" + b"WEBP" + b"\x03" * 2000

EMBED_IMG = ('<html><body><div class="tgme_widget_message_photo">'
             '<img class="tgme_widget_message_photo" '
             'src="https://cdn4.telegram.org/file/ABC123/photo.jpg"></div>'
             '<div class="tgme_widget_message_text">price 85000</div>'
             '</body></html>')
EMBED_BG = ('<a class="tgme_widget_message_photo_wrap" '
            'style="background-image:url(\'https://cdn5.telegram.org/file/XYZ/photo.jpg\')">'
            '</a>')
EMBED_BARE = '<p>see https://cdn4.telegram.org/file/Q/photo.jpg here</p>'
EMBED_ENTITY = ('<div class="tgme_widget_message_photo_wrap" '
                'style="background-image:url(\'https://cdn4.telegram.org/file/A&amp;B/photo.jpg\')">'
                '</div>')
EMBED_DELETED = ('<html><body><div class="tgme_widget_message_text">'
                 'Post not found</div></body></html>')
EMBED_OTHER_HOST = ('<img class="tgme_widget_message_photo" '
                    'src="https://example.com/evil.jpg">')
# Telesco.pe is Telegram's widget CDN: the live t.me embed page serves
# its photos from cdn*.telesco.pe, not cdn*.telegram.org (Beer,
# 2026-12-01 — the live /1523 page carries the photo in the wrap
# anchor's background-image on cdn4.telesco.pe and no telegram.org
# URL at all). The extractor must accept both CDN hosts.
EMBED_TELESCO_BG = ('<a class="tgme_widget_message_photo_wrap blured" '
                    'style="width:533px;background-image:url(\'https://cdn4.telesco.pe/file/Q6BLYcE/photo.jpg\')">'
                    '<div class="tgme_widget_message_photo"></div></a>')
EMBED_TELESCO_IMG = ('<img class="tgme_widget_message_photo" '
                     'src="https://cdn4.telesco.pe/file/ABC123/photo.jpg">')
EMBED_TELESCO_BARE = '<p>see https://cdn4.telesco.pe/file/Q/photo.jpg here</p>'
EMBED_TELESCO_NO_CDN = '<p>see https://telesco.pe/file/Q/photo.jpg here</p>'

POST_URL = "https://t.me/bonakdarjavan/1523"


class ExtractPhotoUrlTests(unittest.TestCase):
    def test_widget_photo_img(self):
        self.assertEqual(
            extract_telegram_photo_url(EMBED_IMG),
            "https://cdn4.telegram.org/file/ABC123/photo.jpg")

    def test_background_image_photo_div(self):
        self.assertEqual(
            extract_telegram_photo_url(EMBED_BG),
            "https://cdn5.telegram.org/file/XYZ/photo.jpg")

    def test_bare_cdn_url_fallback(self):
        self.assertEqual(
            extract_telegram_photo_url(EMBED_BARE),
            "https://cdn4.telegram.org/file/Q/photo.jpg")

    def test_html_entities_unescaped(self):
        self.assertEqual(
            extract_telegram_photo_url(EMBED_ENTITY),
            "https://cdn4.telegram.org/file/A&B/photo.jpg")

    def test_deleted_post_has_no_photo(self):
        self.assertIsNone(extract_telegram_photo_url(EMBED_DELETED))

    def test_empty_page_has_no_photo(self):
        self.assertIsNone(extract_telegram_photo_url(""))

    def test_non_telegram_url_never_returned(self):
        # An img with the photo class but a foreign host must not leak
        # through the bare-cdn fallback either.
        self.assertIsNone(extract_telegram_photo_url(EMBED_OTHER_HOST))

    def test_foreign_background_image_falls_through_to_cdn(self):
        html = ('<a class="tgme_widget_message_photo_wrap" '
                'style="background-image:url(\'https://example.com/x.jpg\')">'
                '</a><p>https://cdn4.telegram.org/file/REAL/photo.jpg</p>')
        self.assertEqual(
            extract_telegram_photo_url(html),
            "https://cdn4.telegram.org/file/REAL/photo.jpg")

    def test_telesco_background_image_photo_div(self):
        # Live Beer page shape: wrap anchor, blured class, telesco.pe.
        self.assertEqual(
            extract_telegram_photo_url(EMBED_TELESCO_BG),
            "https://cdn4.telesco.pe/file/Q6BLYcE/photo.jpg")

    def test_telesco_widget_photo_img(self):
        self.assertEqual(
            extract_telegram_photo_url(EMBED_TELESCO_IMG),
            "https://cdn4.telesco.pe/file/ABC123/photo.jpg")

    def test_telesco_bare_cdn_url_fallback(self):
        self.assertEqual(
            extract_telegram_photo_url(EMBED_TELESCO_BARE),
            "https://cdn4.telesco.pe/file/Q/photo.jpg")

    def test_telesco_without_cdn_prefix_never_returned(self):
        # The bare fallback only accepts cdn<N>.telesco.pe, same as
        # cdn<N>.telegram.org — a bare telesco.pe URL is not a CDN URL.
        self.assertIsNone(extract_telegram_photo_url(EMBED_TELESCO_NO_CDN))


class PhotoBytesExtensionTests(unittest.TestCase):
    def test_jpeg_png_webp_magic(self):
        self.assertEqual(photo_bytes_extension(JPEG), "jpg")
        self.assertEqual(photo_bytes_extension(PNG), "png")
        self.assertEqual(photo_bytes_extension(WEBP), "webp")

    def test_garbage_rejected(self):
        self.assertIsNone(photo_bytes_extension(b"not an image" + b"x" * 2000))

    def test_too_small_rejected(self):
        self.assertIsNone(photo_bytes_extension(b"\xff\xd8\xff"))

    def test_too_large_rejected(self):
        self.assertIsNone(photo_bytes_extension(b"\xff\xd8\xff\xe0" * 3000000))

    def test_non_bytes_rejected(self):
        self.assertIsNone(photo_bytes_extension("not bytes"))


def _page_ok(html):
    return lambda url: (200, html)


def _download_ok(data, mime="image/jpeg"):
    return lambda url: (data, mime)


class FetchTelegramPhotoTests(unittest.TestCase):
    def test_happy_path_returns_base64_round_trip(self):
        result = fetch_telegram_photo(
            POST_URL, fetch_page=_page_ok(EMBED_IMG),
            download=_download_ok(JPEG))
        self.assertTrue(result["ok"], result)
        self.assertEqual(result["status"], 200)
        self.assertEqual(result["photo_url"],
                         "https://cdn4.telegram.org/file/ABC123/photo.jpg")
        self.assertEqual(result["mime"], "image/jpeg")
        self.assertEqual(base64.b64decode(result["bytes_b64"]), JPEG)

    def test_background_image_page_works(self):
        result = fetch_telegram_photo(
            POST_URL, fetch_page=_page_ok(EMBED_BG),
            download=_download_ok(PNG, "image/png"))
        self.assertTrue(result["ok"], result)
        self.assertEqual(result["mime"], "image/png")
        self.assertEqual(base64.b64decode(result["bytes_b64"]), PNG)

    def test_telesco_background_image_page_works(self):
        result = fetch_telegram_photo(
            POST_URL, fetch_page=_page_ok(EMBED_TELESCO_BG),
            download=_download_ok(JPEG))
        self.assertTrue(result["ok"], result)
        self.assertEqual(
            result["photo_url"],
            "https://cdn4.telesco.pe/file/Q6BLYcE/photo.jpg")
        self.assertEqual(base64.b64decode(result["bytes_b64"]), JPEG)

    def test_deleted_post_is_no_photo(self):
        result = fetch_telegram_photo(
            POST_URL, fetch_page=_page_ok(EMBED_DELETED),
            download=_download_ok(JPEG))
        self.assertEqual(result, {"ok": False, "error": "no_photo"})

    def test_embed_fetch_failure(self):
        import requests

        def _boom(url):
            raise requests.RequestException("down")

        result = fetch_telegram_photo(POST_URL, fetch_page=_boom,
                                      download=_download_ok(JPEG))
        self.assertEqual(result, {"ok": False, "error": "fetch_failed"})

    def test_embed_non_200_is_fetch_failed(self):
        result = fetch_telegram_photo(
            POST_URL, fetch_page=lambda url: (404, ""),
            download=_download_ok(JPEG))
        self.assertEqual(result, {"ok": False, "error": "fetch_failed"})

    def test_download_failure(self):
        import requests

        def _boom(url):
            raise requests.RequestException("down")

        result = fetch_telegram_photo(
            POST_URL, fetch_page=_page_ok(EMBED_IMG), download=_boom)
        self.assertEqual(result, {"ok": False, "error": "photo_download_failed"})

    def test_downloaded_garbage_is_invalid_bytes(self):
        result = fetch_telegram_photo(
            POST_URL, fetch_page=_page_ok(EMBED_IMG),
            download=_download_ok(b"not an image" + b"x" * 2000, "text/plain"))
        self.assertEqual(result, {"ok": False, "error": "invalid_bytes"})

    def test_invalid_url_rejected(self):
        self.assertEqual(
            fetch_telegram_photo("https://example.com/not-telegram"),
            {"ok": False, "error": "invalid_url"})
        self.assertEqual(
            fetch_telegram_photo("https://t.me/bonakdarjavan"),
            {"ok": False, "error": "invalid_url"})
        self.assertEqual(
            fetch_telegram_photo(""),
            {"ok": False, "error": "invalid_url"})


if __name__ == "__main__":
    unittest.main()
