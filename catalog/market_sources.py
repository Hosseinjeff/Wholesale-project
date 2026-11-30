"""Keyless market-price sources (Torob, Digikala, Tavily keyless, Emalls).

Host side. The search/fetch call goes through the host — Google 403s the
staging host's IP, and the same egress path is used for these fetches.
WordPress owns validation and the store; this module only fetches listing
data from real pages and matches it deterministically against the product
identity. No price is ever invented: only prices a source actually returned
are kept.

Live probe findings baked in (2026-11-30, this VM's egress):
- Torob: GET api.torob.com/v4/base-product/search/?q=..&page=0 — JSON, prices
  already in تومان, skip is_adv rows (paid ads, often rank 0). HTTP 490/429
  after 2-3 quick requests, recovers after 30-60s: pace 1 request per 45s.
- Digikala: GET api.digikala.com/discovery/api/v2/search?q=..&page=1&sort=22&
  has_selling_stock=1 with browser headers — JSON, prices in RIAL in
  default_variant.price.selling_price (divide by 10 -> تومان). Fresh
  (/fresh/v1/search/, data.products[] directly) is a second pass. The
  /v1/search/ path is dead (404). No block seen at 2s pacing.
- Tavily keyless: POST api.tavily.com/search + header
  X-Tavily-Access-Mode: keyless — no key. Prices live in the result content
  snippets; ~5 quick queries then 429, recovers in ~60s: pace 1 per 15s.
- Emalls: HTML search page https://emalls.ir/لیست-قیمت~skey~<query> — no JSON
  API; prices in تومان on the list page (confirmed on detail pages). No
  throttling seen at 3s spacing; exact-phrase search is brittle (silent
  zero-result pages), so a zero-block first pass retries once with a
  simplified query (brand + item words only).
"""
import html as html_lib
import json
import os
import re
import threading
import time
import urllib.parse
from concurrent.futures import ThreadPoolExecutor

# ---------------------------------------------------------------------------
# Errors
# ---------------------------------------------------------------------------


class MarketSourceError(ValueError):
    """A source fetch failed (transport, bad payload, unexpected shape)."""


class MarketSourceRateLimited(MarketSourceError):
    """The source throttled us (Torob 490, HTTP 429). Back off, never hammer."""


# ---------------------------------------------------------------------------
# Pacing: one interval per provider, durable across requests
# ---------------------------------------------------------------------------

# Minimum seconds between two requests to the same provider. Torob's binding
# limit is its per-IP burst throttle (490 after 2-3 quick requests); the
# probe sustained 1 request per 30-60s. Digikala showed zero 429s at 2s;
# Tavily keyless 429s after ~5 quick queries; Emalls showed no throttle at 3s.
MARKET_SOURCE_INTERVALS = {
    'torob': 45.0,
    'digikala': 2.0,
    'tavily': 15.0,
    'emalls': 3.0,
}
# Torob backoff after a 490/429: wait this long before the source may be
# tried again in a later run (the probe's 490s recovered after 30-60s; the
# unofficial torob-mcp backs off 30 minutes — we take the middle: 10 min).
MARKET_SOURCE_TOROB_COOLDOWN = 600.0

_PACER_LOCK = threading.Lock()
_PACER_STATE = {}  # provider -> last call epoch (monotonic)
_PACER_COOLDOWN_UNTIL = {}  # provider -> monotonic time the cooldown ends
_PACER_FILE = None


def _pacer_file_path():
    """Where the cross-request pacing state lives (best effort, never fatal)."""
    global _PACER_FILE
    if _PACER_FILE is not None:
        return _PACER_FILE
    explicit = (os.getenv('MOLAVI_MARKET_SOURCES_STATE_PATH', '') or '').strip()
    if explicit:
        _PACER_FILE = explicit
        return _PACER_FILE
    base = (os.getenv('PIPELINE_DB_PATH', '') or '').strip()
    directory = os.path.dirname(base) if base and os.path.isabs(base) else ''
    if not directory:
        import tempfile
        directory = tempfile.gettempdir()
    _PACER_FILE = os.path.join(directory, 'market-sources-pacing.json')
    return _PACER_FILE


def _pacer_load():
    try:
        with open(_pacer_file_path(), 'r', encoding='utf-8') as handle:
            data = json.load(handle)
        if isinstance(data, dict):
            for provider, value in (data.get('last_call') or {}).items():
                if isinstance(value, (int, float)):
                    _PACER_STATE.setdefault(provider, float(value))
            for provider, value in (data.get('cooldown_until') or {}).items():
                if isinstance(value, (int, float)):
                    _PACER_COOLDOWN_UNTIL.setdefault(provider, float(value))
    except Exception:
        pass


def _pacer_save(now_mono):
    try:
        with open(_pacer_file_path(), 'w', encoding='utf-8') as handle:
            json.dump({'last_call': dict(_PACER_STATE),
                       'cooldown_until': dict(_PACER_COOLDOWN_UNTIL)},
                      handle)
    except Exception:
        pass


def _pacer_wait(provider, *, sleep=time.sleep, clock=time.monotonic):
    """Sleep until this provider's minimum interval has elapsed.

    Raises MarketSourceRateLimited when the provider is in cooldown (a
    490/429 was seen recently). The timestamp is persisted so the interval
    also holds across separate host requests (each WP batch is its own
    request; without the file the batch boundary would send two Torob calls
    seconds apart).
    """
    interval = MARKET_SOURCE_INTERVALS[provider]
    with _PACER_LOCK:
        _pacer_load()
        now = clock()
        until = _PACER_COOLDOWN_UNTIL.get(provider, 0.0)
        if now < until:
            raise MarketSourceRateLimited(
                f'{provider} is cooling down after throttling')
        last = _PACER_STATE.get(provider)
        wait = interval - (now - last) if last is not None else 0.0
        if wait > 0:
            sleep(wait)
            now = clock()
        _PACER_STATE[provider] = now
        _pacer_save(now)


def _pacer_cooldown(provider, *, clock=time.monotonic):
    with _PACER_LOCK:
        _PACER_COOLDOWN_UNTIL[provider] = clock() + MARKET_SOURCE_TOROB_COOLDOWN
        _pacer_save(clock())


def reset_pacer_for_tests():
    """Drop all in-memory pacing state (tests only)."""
    global _PACER_FILE
    with _PACER_LOCK:
        _PACER_STATE.clear()
        _PACER_COOLDOWN_UNTIL.clear()
        _PACER_FILE = None


# ---------------------------------------------------------------------------
# Normalisation + matching (shared, deterministic)
# ---------------------------------------------------------------------------

_FA_DIGITS = str.maketrans('۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩', '0123456789' * 2)
_ARABIC_LETTERS = str.maketrans({'ي': 'ی', 'ك': 'ک', 'ة': 'ه', 'ؤ': 'و', 'إ': 'ا', 'أ': 'ا', 'ٱ': 'ا'})


def normalize_fa(text):
    """Normalise Persian text for matching: digits, ی/ک, half-space, تون=تن."""
    if not isinstance(text, str):
        return ''
    text = text.translate(_FA_DIGITS).translate(_ARABIC_LETTERS)
    text = text.replace('\u200c', ' ').replace('\u200d', ' ').replace('‌', ' ')
    text = re.sub(r'[^\w\s./×*]', ' ', text, flags=re.UNICODE)
    text = re.sub(r'\s+', ' ', text).strip().lower()
    words = ['تن' if word == 'تون' else word for word in text.split(' ')]
    return ' '.join(word for word in words if word)


def parse_weight_grams(text):
    """Parse a weight/volume in a title into grams (or ml for litres).

    Returns the amount in grams (kg -> x1000, litre -> x1000 ml) or None
    when the title carries no parseable weight/volume.
    """
    normalized = normalize_fa(text)
    match = re.search(r'(\d+(?:[./]\d+)?)\s*(کیلوگرم|کیلو|گرم|لیتر|میلی لیتر|میلیلیتر|سی سی)', normalized)
    if not match:
        return None
    amount = float(match.group(1).replace('/', '.'))
    unit = match.group(2)
    if unit in ('کیلوگرم', 'کیلو', 'لیتر'):
        amount *= 1000
    return amount


def parse_pack_count(text):
    """Parse a pack count from a title ("بسته 24 عددی", "24 عددی", "12-pack").

    Returns the count, or 1 when the title states no pack (a single unit).
    """
    normalized = normalize_fa(text)
    match = re.search(r'(?:بسته|باکس|کارتن|شیرینگ|پک|pack)\s*(?:of\s*)?(\d+)', normalized)
    if match:
        return int(match.group(1))
    match = re.search(r'(\d+)\s*(?:عددی|عدد|تایی)', normalized)
    if match:
        return int(match.group(1))
    match = re.search(r'(\d+)\s*-\s*pack', normalized)
    if match:
        return int(match.group(1))
    return 1


def parse_size_grams(size):
    """Parse an identity size display string (e.g. '500 گرم') into grams/ml."""
    if not isinstance(size, str) or not size.strip():
        return None
    return parse_weight_grams(size)


def identity_terms(identity):
    """The words a listing title must contain: the identity's terms."""
    terms = identity.get('terms') if isinstance(identity, dict) else None
    words = []
    if isinstance(terms, list):
        for term in terms:
            if isinstance(term, str):
                words.extend(normalize_fa(term).split(' '))
    elif isinstance(identity, dict):
        name = identity.get('name')
        if isinstance(name, str):
            words.extend(normalize_fa(name).split(' '))
    return [word for word in words if word]


def identity_query(identity):
    """The search query for an identity: terms + size displays, in Persian."""
    terms = identity_terms(identity)
    parts = list(terms)
    sizes = identity.get('sizes') if isinstance(identity, dict) else None
    if isinstance(sizes, dict):
        for value in sizes.values():
            if isinstance(value, str) and value.strip():
                parts.append(value.strip())
    if not parts and isinstance(identity, dict):
        for key in ('name', 'brand', 'variant'):
            value = identity.get(key)
            if isinstance(value, str) and value.strip():
                parts.append(value.strip())
    return ' '.join(parts)


def identity_pack_count(identity):
    pack = identity.get('pack_count') if isinstance(identity, dict) else None
    return pack if type(pack) is int and pack > 0 else 1


def title_matches(title, identity):
    """Deterministic title check: brand + item words, same size, same pack.

    Fail closed: a title that carries no verifiable weight when the identity
    has a size, or no verifiable pack when the identity wants a pack, does
    NOT match. A different size, brand or pack is not a match.
    """
    normalized = normalize_fa(title)
    if not normalized:
        return False
    title_words = set(normalized.split(' '))
    for term in identity_terms(identity):
        if term not in title_words:
            return False
    sizes = identity.get('sizes') if isinstance(identity, dict) else None
    if isinstance(sizes, dict):
        for value in sizes.values():
            wanted = parse_size_grams(value)
            if wanted is None:
                continue
            found = parse_weight_grams(title)
            if found is None or found != wanted:
                return False
    wanted_pack = identity_pack_count(identity)
    if parse_pack_count(title) != wanted_pack:
        return False
    return True


def valid_price_toman(price):
    """A usable regular price: a positive integer in تومان, sanely bounded."""
    if type(price) is bool or not isinstance(price, (int, float)):
        return None
    if price < 1 or price > 100_000_000:
        return None
    return int(price)


# ---------------------------------------------------------------------------
# Shared HTTP plumbing
# ---------------------------------------------------------------------------

DESKTOP_UA = ('Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 '
              '(KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36')


def _new_session():
    import requests
    return requests.Session()


def _response_text(response):
    try:
        return response.text or ''
    except Exception:
        return ''


def _response_json(response):
    try:
        return response.json()
    except Exception:
        raise MarketSourceError('Source returned invalid JSON')


def _check_throttled(provider, response):
    if response.status_code in (429, 490):
        _pacer_cooldown(provider)
        raise MarketSourceRateLimited(f'{provider} throttled this request')
    if response.status_code != 200:
        raise MarketSourceError(f'{provider} returned HTTP {response.status_code}')


# ---------------------------------------------------------------------------
# Torob
# ---------------------------------------------------------------------------

TOROB_API_URL = 'https://api.torob.com/v4/base-product/search/'
TOROB_HEADERS = {
    'Accept': 'application/json',
    'Accept-Language': 'fa-IR,fa;q=0.9',
    'Origin': 'https://torob.com',
    'Referer': 'https://torob.com/',
    'User-Agent': DESKTOP_UA,
}


def _torob_row(result):
    """Normalise one Torob API result row, or None when it is unusable."""
    if not isinstance(result, dict):
        return None
    if result.get('is_adv'):
        return None  # Paid ad — often rank 0, for a different product.
    title = result.get('name1') or result.get('name') or ''
    if not isinstance(title, str) or not title.strip():
        return None
    price = valid_price_toman(result.get('price'))
    if price is None:
        return None
    url = result.get('web_client_absolute_url') or result.get('url') or ''
    if isinstance(url, str) and url.startswith('/'):
        url = 'https://torob.com' + url
    if not isinstance(url, str) or not url.startswith('https://torob.com/p/'):
        return None
    merchant = result.get('shop_text') or result.get('shop') or ''
    return {
        'title': title.strip(),
        'url': url,
        'merchant': merchant.strip() if isinstance(merchant, str) else '',
        'price': price,
        'currency': 'TMN',
        'provider': 'torob',
    }


def fetch_torob(query, *, session=None, sleep=time.sleep, clock=time.monotonic):
    """One Torob search page: raw listing rows (unmatched — the driver matches)."""
    if not isinstance(query, str) or not query.strip():
        raise MarketSourceError('Torob needs a query')
    _pacer_wait('torob', sleep=sleep, clock=clock)
    session = session or _new_session()
    try:
        response = session.get(
            TOROB_API_URL,
            params={'q': query.strip(), 'page': 0},
            headers=TOROB_HEADERS, timeout=(10, 30))
    except MarketSourceRateLimited:
        raise
    except Exception as exc:
        raise MarketSourceError(f'Torob request failed: {exc}') from exc
    _check_throttled('torob', response)
    data = _response_json(response)
    results = data.get('results') if isinstance(data, dict) else None
    if not isinstance(results, list):
        raise MarketSourceError('Torob returned no results list')
    rows = []
    for result in results:
        row = _torob_row(result)
        if row is not None:
            rows.append(row)
    return rows


# ---------------------------------------------------------------------------
# Digikala (v2 discovery search + Fresh as a second pass)
# ---------------------------------------------------------------------------

DIGIKALA_SEARCH_URL = 'https://api.digikala.com/discovery/api/v2/search'
DIGIKALA_FRESH_URL = 'https://api.digikala.com/fresh/v1/search/'
DIGIKALA_HEADERS = {
    'Accept': 'application/json',
    'Accept-Language': 'fa-IR,fa;q=0.9',
    'Origin': 'https://www.digikala.com',
    'Referer': 'https://www.digikala.com/',
    'x-web-client': 'desktop',
    'x-web-client-id': 'web',
    'User-Agent': DESKTOP_UA,
}


def _digikala_product_rows(products):
    rows = []
    for product in products or []:
        if not isinstance(product, dict):
            continue
        title = product.get('title_fa') or ''
        product_id = product.get('id')
        variant = product.get('default_variant')
        if not isinstance(variant, dict):
            variant = {}
        price = variant.get('price')
        if not isinstance(price, dict):
            price = {}
        selling = price.get('selling_price')
        if not isinstance(title, str) or not title.strip():
            continue
        if type(product_id) is not int:
            continue
        if not isinstance(selling, (int, float)):
            continue
        # Digikala prices are in RIAL: divide by 10 -> تومان.
        toman = valid_price_toman(selling / 10)
        if toman is None:
            continue
        seller = variant.get('seller') or {}
        seller_title = seller.get('title') if isinstance(seller, dict) else None
        rows.append({
            'title': title.strip(),
            'url': f'https://www.digikala.com/product/dkp-{product_id}/',
            'merchant': seller_title if isinstance(seller_title, str) else 'digikala',
            'price': toman,
            'currency': 'TMN',
            'provider': 'digikala',
        })
    return rows


def _digikala_v2_products(data):
    """Walk data.widgets[] -> vertical_product_listing -> product widgets."""
    products = []
    if not isinstance(data, dict):
        return products
    widgets = (data.get('data') or {}).get('widgets') or []
    for widget in widgets:
        if not isinstance(widget, dict):
            continue
        if widget.get('type') != 'vertical_product_listing':
            continue
        inner = (widget.get('data') or {}).get('widgets') or []
        for item in inner:
            if isinstance(item, dict) and item.get('type') == 'product':
                products.append(item.get('data') or {})
    return products


def fetch_digikala(query, *, session=None, sleep=time.sleep, clock=time.monotonic):
    """Digikala v2 search, then Fresh as a second pass; raw rows, unmatched."""
    if not isinstance(query, str) or not query.strip():
        raise MarketSourceError('Digikala needs a query')
    session = session or _new_session()
    params = {'q': query.strip(), 'page': 1, 'sort': 22, 'has_selling_stock': 1}
    rows = []
    _pacer_wait('digikala', sleep=sleep, clock=clock)
    try:
        response = session.get(DIGIKALA_SEARCH_URL, params=params,
                               headers=DIGIKALA_HEADERS, timeout=(10, 30))
    except Exception as exc:
        raise MarketSourceError(f'Digikala request failed: {exc}') from exc
    _check_throttled('digikala', response)
    rows.extend(_digikala_product_rows(_digikala_v2_products(_response_json(response))))
    try:
        _pacer_wait('digikala', sleep=sleep, clock=clock)
        response = session.get(DIGIKALA_FRESH_URL, params=params,
                               headers=DIGIKALA_HEADERS, timeout=(10, 30))
    except (MarketSourceError, MarketSourceRateLimited):
        return rows  # Fresh is a second pass: its failure loses nothing.
    except Exception:
        return rows
    if response.status_code != 200:
        return rows
    try:
        data = _response_json(response)
    except MarketSourceError:
        return rows
    fresh = (data.get('data') or {}).get('products') if isinstance(data, dict) else None
    rows.extend(_digikala_product_rows(fresh))
    return rows


# ---------------------------------------------------------------------------
# Tavily keyless (search snippets carry the price)
# ---------------------------------------------------------------------------

TAVILY_SEARCH_URL = 'https://api.tavily.com/search'
TAVILY_KEYLESS_HEADERS = {
    'Content-Type': 'application/json',
    'X-Tavily-Access-Mode': 'keyless',
    'User-Agent': DESKTOP_UA,
}
_PRICE_RE = re.compile(
    r'([\d۰-۹٠-٩][\d۰-۹٠-٩,\.٬٫]*)\s*(?:(هزار|میلیون|میلیارد)\s*)?(تومان|ریال|تومن)',
    re.UNICODE)
_PRICE_MULTIPLIERS = {'هزار': 1000, 'میلیون': 1000000, 'میلیارد': 1000000000}
# A grocery listing price is never a few hundred تومان: fragments like a
# "5 تومان" discount or a "200 تومان" fee must never become a price.
_SNIPPET_MIN_PRICE_TOMAN = 1000


def extract_snippet_price(text):
    """The listing price in a search snippet, in تومان, or None.

    Prefers an amount near the word قیمت (the listing price is usually
    written as "قیمت: X تومان"); then an "از X تومان" from-price (a range
    "از X الی Y" quotes the cheapest first, Torob-style); otherwise the
    LARGEST تومان/ریال amount (a discount or fee fragment is smaller than
    the price). Persian digits often carry a half-space inside the number
    ("237‌,200 تومان"), so half-spaces are stripped before matching. Bare
    numbers without a unit are NOT prices, and anything below 1,000 تومان
    is a fragment, not a grocery price — a snippet with no credible amount
    yields no price at all.
    """
    if not isinstance(text, str):
        return None
    text = text.replace('\u200c', '').replace('\u200d', '')
    matches = []
    for match in _PRICE_RE.finditer(text):
        raw = match.group(1).translate(_FA_DIGITS)
        raw = re.sub(r'[,٬٫\s]', '', raw)
        if raw.count('.') > 1:  # Thousands separators, not a decimal point.
            raw = raw.replace('.', '')
        try:
            amount = float(raw)
        except ValueError:
            continue
        if amount < 1:
            continue
        amount *= _PRICE_MULTIPLIERS.get(match.group(2) or '', 1)
        if match.group(3) == 'ریال':
            amount = amount / 10
        price = valid_price_toman(amount)
        if price is not None and price >= _SNIPPET_MIN_PRICE_TOMAN:
            matches.append((match.start(), price))
    if not matches:
        return None
    anchored = [price for start, price in matches
                if 'قیمت' in text[max(0, start - 50):start]]
    if anchored:
        return anchored[0]
    from_prices = [price for start, price in matches
                   if text[max(0, start - 6):start].rstrip().endswith('از')]
    if from_prices:
        return from_prices[0]
    return max(price for _, price in matches)


def _tavily_row(result):
    if not isinstance(result, dict):
        return None
    title = result.get('title') or ''
    url = result.get('url') or ''
    content = result.get('content') or ''
    if not isinstance(title, str) or not title.strip():
        return None
    if not isinstance(url, str) or not url.startswith('https://'):
        return None
    price = extract_snippet_price(content)
    if price is None:
        return None
    return {
        'title': title.strip(),
        'url': url,
        'merchant': '',
        'price': price,
        'currency': 'TMN',
        'provider': 'tavily',
        'verified': 'snippet',  # Price comes from a search snippet, not a fetched page.
    }


def fetch_tavily_keyless(query, *, session=None, sleep=time.sleep, clock=time.monotonic):
    """One Tavily keyless search: raw listing rows (unmatched)."""
    if not isinstance(query, str) or not query.strip():
        raise MarketSourceError('Tavily needs a query')
    _pacer_wait('tavily', sleep=sleep, clock=clock)
    session = session or _new_session()
    body = {'query': query.strip() + ' قیمت خرید', 'search_depth': 'basic',
            'max_results': 5, 'include_answer': False}
    try:
        response = session.post(TAVILY_SEARCH_URL, json=body,
                                headers=TAVILY_KEYLESS_HEADERS, timeout=(10, 30))
    except Exception as exc:
        raise MarketSourceError(f'Tavily request failed: {exc}') from exc
    _check_throttled('tavily', response)
    data = _response_json(response)
    results = data.get('results') if isinstance(data, dict) else None
    if not isinstance(results, list):
        raise MarketSourceError('Tavily returned no results list')
    rows = []
    for result in results:
        row = _tavily_row(result)
        if row is not None:
            rows.append(row)
    return rows


# ---------------------------------------------------------------------------
# Emalls (HTML search page — no JSON API)
# ---------------------------------------------------------------------------

EMALLS_SEARCH_PREFIX = 'https://emalls.ir/لیست-قیمت~skey~'
EMALLS_HEADERS = {
    'Accept': 'text/html,application/xhtml+xml',
    'Accept-Language': 'fa-IR,fa;q=0.9',
    'User-Agent': DESKTOP_UA,
}
# One product block: <a class="prd-name" href="...">title</a> ... <div
# class="prd-price">۵,۹۰۰,۰۰۰</div>. The list page never labels the unit;
# detail pages confirm the prices are تومان.
_EMALLS_BLOCK_RE = re.compile(
    r'<a[^>]*class="prd-name"[^>]*href="([^"]+)"[^>]*>(.*?)</a>'
    r'.*?<div[^>]*class="prd-price"[^>]*>(.*?)</div>',
    re.IGNORECASE | re.DOTALL)


def parse_emalls_html(html):
    """Parse an Emalls search page into raw rows (unmatched).

    Empty price divs are out-of-stock listings (ناموجود) — no price, not zero.
    """
    rows = []
    if not isinstance(html, str):
        return rows
    for match in _EMALLS_BLOCK_RE.finditer(html):
        href, raw_title, raw_price = match.groups()
        # The whole page is HTML-entity-encoded (href, title and price are
        # all &#x...; sequences): unescape before any other handling, or
        # every price reads as empty and every title as entities.
        title = html_lib.unescape(re.sub(r'<[^>]+>', '', raw_title or '')).strip()
        price_text = html_lib.unescape(re.sub(r'<[^>]+>', '', raw_price or '')).strip()
        if not title or not price_text:
            continue
        digits = price_text.translate(_FA_DIGITS)
        digits = re.sub(r'[^\d]', '', digits)
        if not digits:
            continue
        price = valid_price_toman(int(digits))
        if price is None:
            continue
        url = html_lib.unescape(href.strip())
        if url.startswith('/'):
            url = 'https://emalls.ir' + url
        if not url.startswith('https://emalls.ir/'):
            continue
        rows.append({
            'title': title,
            'url': url,
            'merchant': '',
            'price': price,
            'currency': 'TMN',
            'provider': 'emalls',
        })
    return rows


def _emalls_simplified_query(identity):
    """Brand + item words only, for the retry when exact search is empty."""
    terms = identity_terms(identity)
    return ' '.join(terms)


def fetch_emalls(query, identity=None, *, session=None, sleep=time.sleep,
                 clock=time.monotonic):
    """One Emalls search; retries once with a simplified query on zero blocks.

    Exact-phrase search is brittle (silent zero-result pages for products
    other sources list easily), so an empty first pass is not a verdict.
    """
    if not isinstance(query, str) or not query.strip():
        raise MarketSourceError('Emalls needs a query')
    session = session or _new_session()
    url = EMALLS_SEARCH_PREFIX + urllib.parse.quote(query.strip())
    _pacer_wait('emalls', sleep=sleep, clock=clock)
    try:
        response = session.get(url, headers=EMALLS_HEADERS, timeout=(10, 30))
    except Exception as exc:
        raise MarketSourceError(f'Emalls request failed: {exc}') from exc
    _check_throttled('emalls', response)
    rows = parse_emalls_html(_response_text(response))
    if rows:
        return rows
    if identity is None:
        return rows
    simplified = _emalls_simplified_query(identity)
    if not simplified or simplified == query.strip():
        return rows
    _pacer_wait('emalls', sleep=sleep, clock=clock)
    try:
        response = session.get(
            EMALLS_SEARCH_PREFIX + urllib.parse.quote(simplified),
            headers=EMALLS_HEADERS, timeout=(10, 30))
    except Exception:
        return rows
    if response.status_code != 200:
        return rows
    return parse_emalls_html(_response_text(response))


# ---------------------------------------------------------------------------
# Fan-out driver
# ---------------------------------------------------------------------------

MARKET_SOURCE_FETCHERS = {
    'torob': fetch_torob,
    'digikala': fetch_digikala,
    'tavily': fetch_tavily_keyless,
    'emalls': fetch_emalls,
}
MARKET_SOURCES_BATCH_SIZE = 5


def match_rows(rows, identity):
    """Keep only the rows whose title matches the identity, as quotes.

    One quote per URL (cheapest wins when a source lists the same URL twice).
    The quote carries the pack the title stated, so WordPress can re-check it.
    """
    quotes = {}
    for row in rows or []:
        if not title_matches(row.get('title') or '', identity):
            continue
        price = valid_price_toman(row.get('price'))
        if price is None:
            continue
        url = row.get('url') or ''
        if not isinstance(url, str) or not url.startswith('https://'):
            continue
        pack = parse_pack_count(row.get('title') or '')
        quote = {
            'title': row['title'],
            'url': url,
            'merchant': row.get('merchant') or '',
            'provider': row.get('provider') or '',
            'pack_count': pack,
            'price': price,
            'currency': 'TMN',
        }
        if row.get('verified'):
            quote['verified'] = row['verified']
        previous = quotes.get(url)
        if previous is None or price < previous['price']:
            quotes[url] = quote
    return sorted(quotes.values(), key=lambda quote: (quote['price'], quote['url']))


def _search_one_source(provider, identity, query, session, sleep, clock):
    # Resolve the fetcher by module attribute at call time (not from a
    # prebuilt dict): tests patch catalog.market_sources.fetch_<provider>
    # and the patch must take effect here.
    if provider == 'torob':
        return fetch_torob(query, session=session, sleep=sleep, clock=clock)
    if provider == 'digikala':
        return fetch_digikala(query, session=session, sleep=sleep, clock=clock)
    if provider == 'tavily':
        return fetch_tavily_keyless(query, session=session, sleep=sleep, clock=clock)
    if provider == 'emalls':
        return fetch_emalls(query, identity, session=session, sleep=sleep, clock=clock)
    raise MarketSourceError(f'Unknown market source: {provider}')


def search_market_sources_for_identity(identity, *, session=None,
                                       sleep=time.sleep, clock=time.monotonic,
                                       providers=None):
    """Fan out across ALL working sources for one identity; merge candidates.

    Sources run concurrently; each has its own pacing. A source that is down,
    capped or throttled is recorded in 'errors' and the others carry the run
    — one source never blocks it. Returns {'found', 'quotes', 'errors'} with
    quotes deduped by URL and sorted cheapest-first.
    """
    query = identity_query(identity)
    if not query:
        raise MarketSourceError('Market source search needs a product identity')
    wanted = list(providers) if providers else list(MARKET_SOURCE_FETCHERS)
    quotes_by_url = {}
    errors = {}

    def run(provider):
        try:
            rows = _search_one_source(provider, identity, query, session, sleep, clock)
            return provider, match_rows(rows, identity), None
        except MarketSourceRateLimited as exc:
            return provider, [], f'rate_limited: {exc}'
        except MarketSourceError as exc:
            return provider, [], str(exc)
        except Exception as exc:  # A source must never take the run down.
            return provider, [], f'{type(exc).__name__}: {exc}'

    with ThreadPoolExecutor(max_workers=len(wanted)) as pool:
        for provider, quotes, error in pool.map(run, wanted):
            if error is not None:
                errors[provider] = error
            for quote in quotes:
                previous = quotes_by_url.get(quote['url'])
                if previous is None or quote['price'] < previous['price']:
                    quotes_by_url[quote['url']] = quote
    quotes = sorted(quotes_by_url.values(), key=lambda quote: (quote['price'], quote['url']))
    return {'found': bool(quotes), 'quotes': quotes, 'errors': errors}


def search_market_sources(identities, *, session=None, sleep=time.sleep,
                          clock=time.monotonic, providers=None,
                          batch_size=MARKET_SOURCES_BATCH_SIZE):
    """Fan out across all sources for every identity, in identity order.

    Returns one entry per identity: {'product_index', 'identity', 'found',
    'quotes', 'errors'}. Raises MarketSourceError only on invalid input
    (empty list, bad batch size, identity with no query) — a failed source
    is per-product data, never an exception.
    """
    if not isinstance(identities, list) or not identities:
        raise MarketSourceError('Market source search needs at least one product')
    if not isinstance(batch_size, int) or batch_size < 1 or batch_size > 10:
        raise MarketSourceError('Market source batch size must be 1..10')
    results = []
    for index, identity in enumerate(identities):
        if not isinstance(identity, dict):
            raise MarketSourceError('Market source identity must be an object')
        outcome = search_market_sources_for_identity(
            identity, session=session, sleep=sleep, clock=clock, providers=providers)
        results.append({'product_index': index, 'identity': identity, **outcome})
    return results
