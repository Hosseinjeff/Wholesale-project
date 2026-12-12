import unittest
import os
from unittest.mock import patch

import requests

import app
from app import (
    extract_telegram_message_text,
    fetch_telegram_page,
    is_valid_telegram_fetch_url,
)

TOKEN = "test-bridge-token-0123456789abcdef"
OWNER = "owner-1"
HEADERS = {"X-Molavi-Reference-Token": TOKEN, "X-Molavi-Actor": OWNER}
POST_URL = "https://t.me/supplier_channel/123"
CHANNEL_URL = "https://t.me/supplier_channel"

# Minimal recorded t.me embed page: a message div with Persian text and a price.
EMBED_PAGE = """<!DOCTYPE html><html><head><title>Telegram</title></head><body>
<div class="tgme_widget_message_wrap"><div class="tgme_widget_message">
<div class="tgme_widget_message_text js-message_text" dir="auto">چای شهرزاد ۴۰۰ گرمی<br>قیمت: ۱۲۵٬۰۰۰ تومان</div>
</div></div></body></html>"""

# A channel page has no message-text div.
CHANNEL_PAGE = """<!DOCTYPE html><html><head><title>Channel</title></head><body>
<div class="tgme_page"><div class="tgme_page_title">Supplier</div></div>
</body></html>"""

NO_MESSAGE_DIV_PAGE = """<!DOCTYPE html><html><body>
<div class="tgme_widget_message_text_missing">gone</div>
</body></html>"""


class _FakeTmeResponse:
    """Recorded t.me response: status plus a body served in chunks."""

    def __init__(self, status_code, page_html):
        self.status_code = status_code
        self._body = page_html.encode("utf-8")

    def iter_content(self, chunk_size=65536):
        for start in range(0, len(self._body), chunk_size):
            yield self._body[start:start + chunk_size]

    def close(self):
        pass


class TelegramFetchRouteTests(unittest.TestCase):
    def setUp(self):
        self._env = patch.dict(os.environ, {
            "REFERENCE_BRIDGE_TOKEN": TOKEN,
            "REFERENCE_OWNER_IDS": OWNER,
        })
        self._env.start()
        self.addCleanup(self._env.stop)
        self._webhook = patch.object(app, "ensure_telegram_webhook")
        self._webhook.start()
        self.addCleanup(self._webhook.stop)
        self.client = app.app.test_client()

    def _post(self, body, headers=HEADERS):
        return self.client.post("/pipeline/telegram-fetch", json=body, headers=headers)

    def _fake_get(self, status_code, page_html):
        calls = []

        def fake_get(url, **kwargs):
            calls.append((url, kwargs))
            return _FakeTmeResponse(status_code, page_html)

        return calls, fake_get

    def test_post_embed_extracts_persian_text_and_price(self):
        calls, fake_get = self._fake_get(200, EMBED_PAGE)
        with patch("app.requests.get", side_effect=fake_get):
            response = self._post({"url": POST_URL})
        self.assertEqual(response.status_code, 200)
        self.assertEqual(response.get_json(), {
            "ok": True,
            "status": 200,
            "text": "چای شهرزاد ۴۰۰ گرمی\nقیمت: ۱۲۵٬۰۰۰ تومان",
        })
        self.assertEqual(response.headers.get("Cache-Control"), "no-store")
        self.assertEqual(calls[0][0], POST_URL + "?embed=1")
        self.assertEqual(calls[0][1]["timeout"], 15)
        self.assertFalse(calls[0][1]["allow_redirects"])

    def test_post_without_message_div_returns_null_text(self):
        _, fake_get = self._fake_get(200, NO_MESSAGE_DIV_PAGE)
        with patch("app.requests.get", side_effect=fake_get):
            response = self._post({"url": POST_URL})
        self.assertEqual(response.status_code, 200)
        self.assertEqual(response.get_json(), {"ok": True, "status": 200, "text": None})

    def test_channel_page_returns_null_text_and_fetches_as_is(self):
        calls, fake_get = self._fake_get(200, CHANNEL_PAGE)
        with patch("app.requests.get", side_effect=fake_get):
            response = self._post({"url": CHANNEL_URL})
        self.assertEqual(response.status_code, 200)
        self.assertEqual(response.get_json(), {"ok": True, "status": 200, "text": None})
        self.assertEqual(calls[0][0], CHANNEL_URL)

    def test_tme_error_statuses_pass_through_with_null_text(self):
        for status in (403, 429, 404, 500):
            _, fake_get = self._fake_get(status, NO_MESSAGE_DIV_PAGE)
            with patch("app.requests.get", side_effect=fake_get):
                response = self._post({"url": POST_URL})
            self.assertEqual(response.status_code, 200, f"t.me status {status}")
            self.assertEqual(response.get_json(),
                             {"ok": True, "status": status, "text": None},
                             f"t.me status {status}")

    def test_invalid_urls_are_rejected(self):
        invalid_bodies = [
            {"url": "https://evil.example/supplier_channel/123"},
            {"url": "http://t.me/supplier_channel/123"},
            {"url": "https://t.me/s/supplier_channel/123"},
            {"url": "https://bale.ai/supplier_channel/123"},
            {"url": "https://t.me/supplier_channel/abc"},
            {"url": "https://t.me/ab/123"},
            {"url": "https://t.me/" + "a" * 300 + "/123"},
            {"url": "https://t.me/supplier_channel/1234567890123"},
            {},
            {"url": POST_URL, "extra": "nope"},
            {"url": 123},
            {"url": ""},
        ]
        with patch("app.requests.get") as get:
            for body in invalid_bodies:
                response = self._post(body)
                self.assertEqual(response.status_code, 400, f"body {body!r}")
                self.assertEqual(response.get_json(),
                                 {"ok": False, "error": "invalid_body"}, f"body {body!r}")
            get.assert_not_called()

    def test_non_json_body_is_rejected(self):
        with patch("app.requests.get") as get:
            response = self.client.post("/pipeline/telegram-fetch",
                                        data="not json",
                                        content_type="text/plain",
                                        headers=HEADERS)
        self.assertEqual(response.status_code, 400)
        self.assertEqual(response.get_json(), {"ok": False, "error": "invalid_body"})
        get.assert_not_called()

    def test_missing_or_wrong_token_returns_401(self):
        with patch("app.requests.get") as get:
            no_headers = self.client.post("/pipeline/telegram-fetch",
                                          json={"url": POST_URL})
            self.assertEqual(no_headers.status_code, 401)
            self.assertEqual(no_headers.get_json(), {"ok": False, "error": "unauthorized"})
            wrong_token = self._post({"url": POST_URL}, headers={
                "X-Molavi-Reference-Token": "wrong-token-0123456789abcdef",
                "X-Molavi-Actor": OWNER,
            })
            self.assertEqual(wrong_token.status_code, 401)
            get.assert_not_called()

    def test_valid_token_with_unknown_actor_returns_403(self):
        with patch("app.requests.get") as get:
            response = self._post({"url": POST_URL}, headers={
                "X-Molavi-Reference-Token": TOKEN,
                "X-Molavi-Actor": "someone-else",
            })
        self.assertEqual(response.status_code, 403)
        self.assertEqual(response.get_json(), {"ok": False, "error": "owner_required"})
        get.assert_not_called()

    def test_unconfigured_returns_503(self):
        with patch("app.requests.get") as get:
            with patch.dict(os.environ, {"REFERENCE_BRIDGE_TOKEN": "short"}):
                response = self._post({"url": POST_URL})
            self.assertEqual(response.status_code, 503)
            self.assertEqual(response.get_json(), {"ok": False, "error": "unconfigured"})
            with patch.dict(os.environ, {"REFERENCE_OWNER_IDS": ""}):
                response = self._post({"url": POST_URL})
            self.assertEqual(response.status_code, 503)
            self.assertEqual(response.get_json(), {"ok": False, "error": "unconfigured"})
            get.assert_not_called()

    def test_requests_timeout_returns_200_fetch_failed(self):
        with patch("app.requests.get", side_effect=requests.Timeout("timed out")):
            response = self._post({"url": POST_URL})
        self.assertEqual(response.status_code, 200)
        self.assertEqual(response.get_json(), {"ok": False, "error": "fetch_failed"})

    def test_requests_connection_error_returns_200_fetch_failed(self):
        with patch("app.requests.get",
                   side_effect=requests.ConnectionError("dns failed")):
            response = self._post({"url": POST_URL})
        self.assertEqual(response.status_code, 200)
        self.assertEqual(response.get_json(), {"ok": False, "error": "fetch_failed"})


class TelegramFetchHelperTests(unittest.TestCase):
    def test_url_validation(self):
        self.assertTrue(is_valid_telegram_fetch_url("https://t.me/supplier_channel/123"))
        self.assertTrue(is_valid_telegram_fetch_url("https://t.me/supplier_channel"))
        self.assertTrue(is_valid_telegram_fetch_url("https://t.me/abcde"))
        self.assertFalse(is_valid_telegram_fetch_url("https://t.me/s/supplier_channel/123"))
        self.assertFalse(is_valid_telegram_fetch_url("http://t.me/supplier_channel/123"))
        self.assertFalse(is_valid_telegram_fetch_url("https://bale.ai/supplier_channel/123"))
        self.assertFalse(is_valid_telegram_fetch_url("https://t.me/supplier_channel/abc"))
        self.assertFalse(is_valid_telegram_fetch_url(None))
        self.assertFalse(is_valid_telegram_fetch_url(123))

    def test_extraction_unescapes_entities_and_strips(self):
        page = ('<div class="tgme_widget_message_text">'
                'چای &amp; قند &lt;ویژه&gt;</div>')
        self.assertEqual(extract_telegram_message_text(page), "چای & قند <ویژه>")

    def test_extraction_returns_none_for_empty_div(self):
        self.assertIsNone(extract_telegram_message_text(
            '<div class="tgme_widget_message_text">   </div>'))
        self.assertIsNone(extract_telegram_message_text(""))
        self.assertIsNone(extract_telegram_message_text(None))

    def test_fetch_caps_body_at_300000_bytes(self):
        big_page = "<div>" + "x" * 400000 + "</div>"
        with patch("app.requests.get",
                   return_value=_FakeTmeResponse(200, big_page)):
            status, text = fetch_telegram_page(POST_URL)
        self.assertEqual(status, 200)
        self.assertEqual(len(text.encode("utf-8")), 300000)


if __name__ == "__main__":
    unittest.main()
