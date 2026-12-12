"""Supplier-post photo for the WP-media thumbnail fix (2026-12-01).

Dashboard cards render product photos through the host's /media/file/<id>,
which asks Telegram with the staging bot's token — but a Telegram file_id
only works for the bot that received the photo, and these ids came from the
supplier-channel harvest, so Telegram 400s most of them. The fix stores
each photo once in WordPress media; WordPress cannot fetch t.me itself
(staging blocks all outbound HTTP except the bridge host), so the host
fetches the photo here and returns the bytes to WordPress.

Route probe (2026-12-01, Main chat): the host's telegram-fetch returns
real post text (HTTP 200, 532 chars for the Beer post); WP-direct is dead
by staging policy. The host had NO photo handling at all — this module
adds it: fetch the t.me embed page, extract the photo URL, download the
bytes, validate them, return base64. WordPress calls it via
POST /pipeline/telegram-photo (see app.py telegram_photo_route).

This module imports nothing from app.py (no circular import): the embed
fetch below mirrors fetch_telegram_page's behaviour (embed ?embed=1, same
UA, same body cap). No network in tests — fetch/download are injectable.
"""
import base64
import html as _html
import re

import requests

TELEGRAM_PHOTO_POST_URL_RE = re.compile(
    r"^https://t\.me/[A-Za-z0-9_]{5,64}/[0-9]{1,12}$")
TELEGRAM_PHOTO_CDN_RE = re.compile(
    r"https://cdn\d+\.(?:telegram\.org|telesco\.pe)/file/[^\"'\s<>]+",
    re.IGNORECASE)
TELEGRAM_PHOTO_MAX_EMBED_BYTES = 300000
TELEGRAM_PHOTO_TIMEOUT_SEC = 15
TELEGRAM_PHOTO_USER_AGENT = (
    "Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 "
    "(KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36")
TELEGRAM_PHOTO_MAX_BYTES = 8000000
TELEGRAM_PHOTO_MIN_BYTES = 1024


class TelegramPhotoError(Exception):
    """One photo step failed; carries the short error code the route returns."""

    def __init__(self, code):
        super().__init__(code)
        self.code = code


def is_valid_telegram_photo_url(url):
    """True only for a t.me channel-POST URL (a photo needs a post page)."""
    return (isinstance(url, str) and len(url) <= 200
            and TELEGRAM_PHOTO_POST_URL_RE.fullmatch(url) is not None)


def _is_telegram_cdn_url(url):
    """True only for a Telegram CDN file URL — cdn*.telegram.org, or
    cdn*.telesco.pe, Telegram's widget CDN. The t.me embed page serves
    its photos from telesco.pe, not telegram.org (Beer, 2026-12-01:
    the live page carries the photo on cdn4.telesco.pe and no
    telegram.org URL at all). A photo img pointing anywhere else is
    not a Telegram photo and must never be fetched."""
    return (isinstance(url, str)
            and re.fullmatch(r"https://cdn\d+\.(?:telegram\.org|telesco\.pe)/file/\S+",
                             url, re.IGNORECASE) is not None)


def extract_telegram_photo_url(page_html):
    """Photo URL out of a t.me embed page, or None when the page has none.

    Prefers the widget photo img; then a background-image photo div;
    then any Telegram CDN file URL. A deleted-post page (message
    text only, no photo markup) returns None. HTML entities in the URL
    are unescaped. Only cdn.telegram.org / cdn.telesco.pe URLs are
    ever returned.
    """
    if not isinstance(page_html, str) or not page_html:
        return None
    m = re.search(
        r'<img[^>]*\btgme_widget_message_photo\b[^>]*\bsrc=["\']([^"\']+)["\']',
        page_html, re.IGNORECASE)
    if m:
        candidate = _html.unescape(m.group(1))
        if _is_telegram_cdn_url(candidate):
            return candidate
    m = re.search(
        r'<img[^>]*\bsrc=["\']([^"\']+)["\'][^>]*\btgme_widget_message_photo\b',
        page_html, re.IGNORECASE)
    if m:
        candidate = _html.unescape(m.group(1))
        if _is_telegram_cdn_url(candidate):
            return candidate
    m = re.search(
        r'tgme_widget_message_photo[^>]*style=["\'][^"\']*url\(["\']?([^"\')]+)["\']?\)',
        page_html, re.IGNORECASE)
    if m:
        candidate = _html.unescape(m.group(1))
        if _is_telegram_cdn_url(candidate):
            return candidate
    m = TELEGRAM_PHOTO_CDN_RE.search(page_html)
    if m:
        return _html.unescape(m.group(0))
    return None


def photo_bytes_extension(data):
    """Image extension from magic bytes, or None when not a photo."""
    if not isinstance(data, (bytes, bytearray)):
        return None
    n = len(data)
    if n < TELEGRAM_PHOTO_MIN_BYTES or n > TELEGRAM_PHOTO_MAX_BYTES:
        return None
    if data[:3] == b"\xff\xd8\xff":
        return "jpg"
    if data[:4] == b"\x89PNG":
        return "png"
    if data[:4] == b"RIFF" and data[8:12] == b"WEBP":
        return "webp"
    return None


def _fetch_embed_page(url):
    """GET a t.me post URL in embed form; return (http_status, page_text).

    Mirrors app.py fetch_telegram_page (same UA, timeout, body cap).
    Raises requests.RequestException when the fetch cannot complete.
    """
    fetch_url = url + "?embed=1"
    response = requests.get(fetch_url, timeout=TELEGRAM_PHOTO_TIMEOUT_SEC,
                            headers={"User-Agent": TELEGRAM_PHOTO_USER_AGENT},
                            allow_redirects=False, stream=True)
    try:
        chunks = []
        remaining = TELEGRAM_PHOTO_MAX_EMBED_BYTES
        for chunk in response.iter_content(chunk_size=65536):
            if not chunk:
                continue
            chunks.append(chunk[:remaining])
            remaining -= len(chunks[-1])
            if remaining <= 0:
                break
        body = b"".join(chunks)
    finally:
        try:
            response.close()
        except Exception:
            pass
    return response.status_code, body.decode("utf-8", errors="replace")


def _download_photo_bytes(url):
    """GET a photo URL; return (bytes, mime) or raise TelegramPhotoError.

    Follows CDN redirects. Caps the body at TELEGRAM_PHOTO_MAX_BYTES and
    validates magic bytes — a non-photo (or oversized) response is
    'invalid_bytes', a transport failure 'photo_download_failed'.
    """
    try:
        response = requests.get(url, timeout=TELEGRAM_PHOTO_TIMEOUT_SEC,
                                headers={"User-Agent": TELEGRAM_PHOTO_USER_AGENT},
                                allow_redirects=True, stream=True)
    except requests.RequestException:
        raise TelegramPhotoError("photo_download_failed")
    try:
        if response.status_code != 200:
            raise TelegramPhotoError("photo_download_failed")
        chunks = []
        total = 0
        for chunk in response.iter_content(chunk_size=65536):
            if not chunk:
                continue
            total += len(chunk)
            if total > TELEGRAM_PHOTO_MAX_BYTES:
                raise TelegramPhotoError("invalid_bytes")
            chunks.append(chunk)
        data = b"".join(chunks)
    finally:
        try:
            response.close()
        except Exception:
            pass
    mime = (response.headers.get("content-type") or "").split(";")[0].strip()
    if photo_bytes_extension(data) is None:
        raise TelegramPhotoError("invalid_bytes")
    return data, (mime or "image/jpeg")


def fetch_telegram_photo(url, fetch_page=None, download=None):
    """Fetch one supplier-post photo; return the route's result dict.

    fetch_page(url) -> (status, html) and download(photo_url) ->
    (bytes, mime) are injectable for tests; defaults do real network.
    Success: {'ok': True, 'status', 'photo_url', 'mime', 'bytes_b64'}.
    Failure: {'ok': False, 'error': <code>} — invalid_url, fetch_failed,
    no_photo, photo_download_failed, invalid_bytes. Never raises for a
    per-post failure; transport errors inside the injected/default
    fetchers surface as fetch_failed / photo_download_failed.
    """
    if not is_valid_telegram_photo_url(url):
        return {"ok": False, "error": "invalid_url"}
    fetch = fetch_page or _fetch_embed_page
    try:
        status, page_html = fetch(url)
    except requests.RequestException:
        return {"ok": False, "error": "fetch_failed"}
    except Exception:
        return {"ok": False, "error": "fetch_failed"}
    if status != 200:
        return {"ok": False, "error": "fetch_failed"}
    photo_url = extract_telegram_photo_url(page_html)
    if photo_url is None or not photo_url.startswith("https://"):
        return {"ok": False, "error": "no_photo"}
    get_bytes = download or _download_photo_bytes
    try:
        data, mime = get_bytes(photo_url)
    except TelegramPhotoError as exc:
        return {"ok": False, "error": exc.code}
    except requests.RequestException:
        return {"ok": False, "error": "photo_download_failed"}
    except Exception:
        return {"ok": False, "error": "photo_download_failed"}
    if photo_bytes_extension(data) is None:
        return {"ok": False, "error": "invalid_bytes"}
    return {"ok": True, "status": status, "photo_url": photo_url,
            "mime": mime, "bytes_b64": base64.b64encode(data).decode("ascii")}
