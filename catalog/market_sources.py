"""Keyless market-price sources (Torob, Digikala, Tavily keyless, Emalls,
Exa keyless MCP, Firecrawl scrape for JS-shell pages).

Host side. The search/fetch call goes through the host — Google 403s the
staging host's IP, and the same egress path is used for these fetches.
WordPress owns validation and the store; this module only fetches listing
data from real pages and matches it deterministically against the product
identity. No price is ever invented: only prices a source actually returned
are kept.

Regular prices (step 3, 2026-12-01): a quote carries `regular_price`
only when its source stated one — Digikala's `rrp_price` (verified live
2026-12-01: variant price carries rrp_price above selling_price), or a
search snippet that labels an amount as the before-discount price
(extract_snippet_prices). Torob search rows carry only `price`, and the
Emalls list page shows a single price with no old-price markup (both
verified live 2026-12-01) — those quotes carry no regular price, and the
WordPress Tier-1 page check remains their only upgrade path.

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
- Exa keyless MCP (step 5): POST https://mcp.exa.ai/mcp, web_search_exa —
  no key. Results carry prices in the highlights text. Unpublished
  per-IP cap (429'd on this egress in the Nov 30 sweep, cleared by Dec 1):
  pace 1 per 15s, bonus source only.
- Firecrawl scrape (step 5): firecrawl_scrape on the same MCP server
  returns rendered markdown for JS-shell pages (hyper-bazar, bonakstar,
  buskool all verified live 2026-12-01). Digikala's rendered page is too
  noisy for the extractor — scrape is never used for Digikala.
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
# Step 5: Exa keyless MCP shares the Tavily-keyless class (unpublished
# per-IP cap — it 429'd on this egress in the Nov 30 sweep, then cleared;
# pace like Tavily keyless). Firecrawl scrape is a page fetch, not a
# search — paced like the Firecrawl search.
MARKET_SOURCE_INTERVALS = {
    'torob': 45.0,
    'digikala': 2.0,
    'tavily': 15.0,
    'tavily_keyed': 5.0,
    'serper': 2.0,
    'firecrawl': 5.0,
    'exa': 15.0,
    'firecrawl_scrape': 5.0,
    'emalls': 3.0,
}
# Torob backoff after a 490/429: wait this long before the source may be
# tried again in a later run (the probe's 490s recovered after 30-60s; the
# unofficial torob-mcp backs off 30 minutes — we take the middle: 10 min).
MARKET_SOURCE_TOROB_COOLDOWN = 600.0
# Daily keyed-credit budget (2026-12-03, daily price-check): the keyed
# layer (Serper, keyed Tavily) spends 1 credit per search with no cap in
# code — a duplicate fan-out batch used to re-spend them (Dec 3: 9
# byte-identical repeat POSTs). One full daily pass over the unpriced pool
# (~107 identities) needs ~107 searches per keyed source, so the cap sits
# at 200 per provider per Pacific day: a full pass plus one re-run fits,
# a runaway duplicate run stops instead of spending. Reaching the cap
# raises MarketSourceRateLimited, so the run continues with the sources
# that still have budget and the cap lands in results[].errors.
MARKET_SOURCE_KEYED_DAILY_CAP = 200
MARKET_SOURCE_KEYED_PROVIDERS = ('tavily_keyed', 'serper')

_PACER_LOCK = threading.Lock()
_PACER_STATE = {}  # provider -> last call epoch (monotonic)
_PACER_COOLDOWN_UNTIL = {}  # provider -> monotonic time the cooldown ends
_KEYED_SPEND = {}  # Pacific day -> {provider -> searches spent}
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
            for day, spend in (data.get('keyed_spend') or {}).items():
                if isinstance(spend, dict):
                    _KEYED_SPEND.setdefault(day, {}).update(
                        {p: int(v) for p, v in spend.items()
                         if isinstance(v, (int, float))})
    except Exception:
        pass


def _pacer_save(now_mono):
    try:
        with open(_pacer_file_path(), 'w', encoding='utf-8') as handle:
            json.dump({'last_call': dict(_PACER_STATE),
                       'cooldown_until': dict(_PACER_COOLDOWN_UNTIL),
                       'keyed_spend': dict(_KEYED_SPEND)},
                      handle)
    except Exception:
        pass


def _keyed_pacific_day():
    """Today in America/Los_Angeles — the day the supplement pass counts by."""
    try:
        from zoneinfo import ZoneInfo
        from datetime import datetime
        return datetime.now(ZoneInfo('America/Los_Angeles')).strftime('%Y-%m-%d')
    except Exception:
        from datetime import datetime, timezone, timedelta
        return (datetime.now(timezone.utc) - timedelta(hours=8)).strftime('%Y-%m-%d')


def _keyed_spend_check(provider):
    """Raise when this keyed provider already spent its daily credit budget.

    Best effort: a state file that cannot be read counts as zero spent
    (fail open — a missing file must never block the daily pass), but a
    recorded count at the cap stops the spend cold.
    """
    if provider not in MARKET_SOURCE_KEYED_PROVIDERS:
        return
    with _PACER_LOCK:
        _pacer_load()
        spent = int(_KEYED_SPEND.get(_keyed_pacific_day(), {}).get(provider, 0))
    if spent >= MARKET_SOURCE_KEYED_DAILY_CAP:
        raise MarketSourceRateLimited(
            f'{provider} daily keyed budget spent ({spent}/{MARKET_SOURCE_KEYED_DAILY_CAP})')


def _keyed_spend_record(provider):
    """Record one keyed search against today's Pacific-day budget."""
    if provider not in MARKET_SOURCE_KEYED_PROVIDERS:
        return
    with _PACER_LOCK:
        _pacer_load()
        day = _keyed_pacific_day()
        _KEYED_SPEND.setdefault(day, {})
        _KEYED_SPEND[day][provider] = int(_KEYED_SPEND[day].get(provider, 0)) + 1
        # Keep only the last few days so the state file never grows.
        for old in sorted(_KEYED_SPEND)[:-7]:
            del _KEYED_SPEND[old]
        _pacer_save(time.monotonic())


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
        _KEYED_SPEND.clear()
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

    Returns the count, 1 when the title states no pack (a single unit), or
    None when the title states two DIFFERENT counts (Step 4: no single
    basis — callers fail closed instead of taking the first match).
    Agreeing repeats ("باکس 24 عددی") are one count, not a disagreement.
    """
    normalized = normalize_fa(text)
    counts = set()
    for pattern in (r'(?:بسته|باکس|کارتن|شیرینگ|پک|pack)\s*(?:of\s*)?(\d+)',
                    r'(\d+)\s*(?:عددی|عدد|تایی)',
                    # Step 4: "12-pack" reads as "12 pack" after normalize_fa
                    # strips the hyphen, so the old (\d+)\s*-\s*pack pattern
                    # could never match — match the normalised form.
                    r'(\d+)\s*pack\b'):
        counts.update(int(value) for value in re.findall(pattern, normalized))
    if len(counts) > 1:
        return None
    if counts:
        return counts.pop()
    return 1


# Step 4 — explicit per-unit statements ("قیمت هر عدد: 239,000 تومان").
# The same labels the WP page check uses
# (molavi_domain_market_stated_unit_prices). Amounts in ریال are converted
# to تومان.
_STATED_UNIT_LABELS = (
    'قیمت هر عدد', 'هر عدد', 'قیمت هر واحد', 'قیمت واحد', 'قیمت تکی',
    'هر دونه', 'دونه ای', 'فی',
)


def find_stated_unit_prices(text):
    """Distinct per-unit amounts a text states explicitly, in تومان.

    Only an amount the text itself labels as per-unit counts. Returns a
    set: empty when nothing is stated, several values when the text states
    contradictory amounts (the caller fails closed on that). The text is
    NOT run through normalize_fa: that strips commas, so "239,000" would
    read as 239 — only digits, Arabic letters and half-spaces are unified.
    """
    if not isinstance(text, str):
        return set()
    normalized = text.translate(_FA_DIGITS).translate(_ARABIC_LETTERS)
    normalized = normalized.replace('\u200c', ' ').replace('\u200d', ' ')
    normalized = re.sub(r'\s+', ' ', normalized).strip()
    amounts = set()
    for label in _STATED_UNIT_LABELS:
        for match in re.finditer(
                r'(?<![\w])' + re.escape(label)
                + r'\s*[:：]?\s*([\d,٬]+)(?:\s*(تومان|ریال))?',
                normalized):
            value = int(match.group(1).replace(',', '').replace('٬', ''))
            if match.group(2) == 'ریال':
                value = round(value / 10)
            if 1 <= value <= 100_000_000:
                amounts.add(value)
    return amounts


def parse_stated_unit_price(text):
    """The single per-unit amount a text states, or None.

    None covers both "nothing stated" and "contradictory amounts stated" —
    callers that must tell those apart use find_stated_unit_prices.
    """
    amounts = find_stated_unit_prices(text)
    if len(amounts) == 1:
        return amounts.pop()
    return None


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


def _mcp_call(endpoint, tool, arguments, *, session=None, timeout=(10, 60)):
    """One MCP tools/call (initialize + call) over streamable HTTP.

    Keyless MCP search endpoints (Firecrawl) speak JSON-RPC, not plain REST:
    first `initialize`, then `tools/call`. The server requires
    `Accept: application/json, text/event-stream` and may answer with plain
    JSON or with an SSE stream. The SSE variant carries the result JSON on a
    `data:` line, but the JSON may span several physical lines (the embedded
    search-result text holds literal newlines), so the payload is recovered
    by joining the event's lines and parsing with `strict=False`. The body
    is decoded as UTF-8 explicitly (requests would otherwise guess
    ISO-8859-1 for text/event-stream and mangle Persian text). Returns the
    parsed `result` dict. Raises MarketSourceError / MarketSourceRateLimited
    on any failure — the caller records it per-source and the others carry
    the run. No key is involved.
    """
    session = session or _new_session()
    headers = {'Content-Type': 'application/json',
               'Accept': 'application/json, text/event-stream',
               'User-Agent': DESKTOP_UA}

    def _parse(raw_bytes):
        text = raw_bytes.decode('utf-8', errors='replace').strip()
        if not text:
            raise MarketSourceError('MCP returned an empty response')
        # One event's payload: everything from the first `data:` line to
        # the blank line that ends the event (bare continuation lines belong
        # to the same payload — the embedded JSON holds literal newlines).
        payload = None
        if text.startswith('{'):
            payload = text
        else:
            lines = text.splitlines()
            for index, line in enumerate(lines):
                if line.startswith('data:'):
                    collected = [line[5:].lstrip()]
                    for following in lines[index + 1:]:
                        if not following.strip():
                            break
                        collected.append(following[5:].lstrip()
                                         if following.startswith('data:')
                                         else following)
                    payload = '\n'.join(collected)
                    break
        if payload is None:
            raise MarketSourceError('MCP returned an unparseable response')
        try:
            data = json.loads(payload, strict=False)
        except ValueError:
            raise MarketSourceError('MCP returned an unparseable response') from None
        if not isinstance(data, dict) or ('result' not in data and 'error' not in data):
            raise MarketSourceError('MCP returned an unparseable response')
        return data

    def _post(payload):
        try:
            response = session.post(endpoint, json=payload, headers=headers,
                                    timeout=timeout)
        except Exception as exc:
            raise MarketSourceError(f'MCP request failed: {exc}') from exc
        if response.status_code == 429:
            raise MarketSourceRateLimited('MCP rate-limited (429)')
        if response.status_code != 200:
            raise MarketSourceError(f'MCP returned HTTP {response.status_code}')
        return _parse(response.content or b'')

    _post({"jsonrpc": "2.0", "id": 1, "method": "initialize",
           "params": {"protocolVersion": "2024-11-05", "capabilities": {},
                      "clientInfo": {"name": "molavisale", "version": "1.0"}}})
    data = _post({"jsonrpc": "2.0", "id": 2, "method": "tools/call",
                  "params": {"name": tool, "arguments": arguments}})
    if isinstance(data.get('error'), dict):
        raise MarketSourceError(
            f"MCP error: {data['error'].get('message') or 'unknown'}")
    result = data.get('result')
    if not isinstance(result, dict):
        raise MarketSourceError('MCP returned no result')
    return result


def _surrogate_header(credential_name):
    """Return the auth header for a keyed source via its connector surrogate.

    The key itself never appears here: dynamic_credentials fetches an
    hsurr: surrogate from authd and the egress proxy swaps it for the real
    credential on the approved request to the registered host. Returns None
    when the connector helper or the surrogate is unavailable — the source
    then fails closed (recorded in the run's errors, never a crash).
    """
    try:
        import sys
        sys.path.insert(0, '/opt/muse/skills/custom-connector-setup/bin')
        from dynamic_credentials import dynamic_credential_entry
        entry = dynamic_credential_entry(credential_name)
    except Exception:
        return None
    surrogate = str(entry.get('surrogate') or '').strip()
    if not surrogate.startswith('hsurr:'):
        return None
    placement = entry.get('placement')
    if placement == 'bearer_header':
        return {'Authorization': f'Bearer {surrogate}'}
    if isinstance(placement, dict) and isinstance(placement.get('custom_header'), str):
        return {placement['custom_header']: surrogate}
    return None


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
        # Digikala's variant price also carries rrp_price (the recommended
        # retail / shelf price in RIAL) when the listing is discounted:
        # that IS the regular price for the same item, same basis as the
        # selling price. Attached only when it is genuinely above the
        # selling price; a listing with no discount carries no regular.
        rrp = price.get('rrp_price')
        regular = None
        if isinstance(rrp, (int, float)) and isinstance(selling, (int, float)) and rrp > selling:
            regular = valid_price_toman(rrp / 10)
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
        row = {
            'title': title.strip(),
            'url': f'https://www.digikala.com/product/dkp-{product_id}/',
            'merchant': seller_title if isinstance(seller_title, str) else 'digikala',
            'price': toman,
            'currency': 'TMN',
            'provider': 'digikala',
        }
        if regular is not None:
            row['regular_price'] = regular
        rows.append(row)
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
    yields no price at all. When the snippet states a labelled
    before-discount price, the listing price is the discounted amount,
    not the labelled one — see extract_snippet_prices.
    """
    sale, _regular = extract_snippet_prices(text)
    return sale


# Labels that mark an amount in a snippet as the shelf price BEFORE
# discount (the regular price), as opposed to the sale price. A snippet
# that only states one price, or two prices with no label, yields no
# regular price — the second amount could be a fee, a pack total, or
# another seller's price, and guessing would manufacture a regular.
# Step 5: buskool states the consumer (shelf) price explicitly in free
# text ("مصرف کننده 290,000", "قیمت مصرف ...") — a consumer price IS a
# regular price by definition, so those two labels join the list. The
# same adjacency rule applies: the label must sit next to the amount.
_SNIPPET_REGULAR_LABELS = ('بدون تخفیف', 'قیمت اصلی', 'قبل از تخفیف',
                           'قیمت قبل', 'خط خورده', 'مصرف کننده',
                           'قیمت مصرف')


def _snippet_amounts(text):
    """All (start, end, price) تومان amounts in a snippet, in text order."""
    amounts = []
    for match in _PRICE_RE.finditer(text):
        raw = match.group(1).translate(_FA_DIGITS)
        raw = re.sub(r'[,٬٫\s]', '', raw)
        if raw.count('.') > 1:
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
            amounts.append((match.start(), match.end(), price))
    return amounts


def extract_snippet_prices(text):
    """The (sale, regular) prices in a search snippet, in تومان.

    The sale price follows the same preference as before: an amount near
    the word قیمت, then an "از X تومان" from-price, otherwise the largest
    amount. The regular price is ONLY an amount the snippet itself labels
    as the before-discount price (see _SNIPPET_REGULAR_LABELS) — and the
    sale price is then re-derived from the remaining amounts, because the
    labelled regular would otherwise be picked up as the sale price
    (it sits next to قیمت too). A labelled amount at/below the sale price,
    or a snippet with no other amount, yields no regular price.
    Fail-closed: no regular price is ever inferred from a bare second
    number.
    """
    if not isinstance(text, str):
        return None, None
    text = text.replace('\u200c', '').replace('\u200d', '')
    amounts = _snippet_amounts(text)
    if not amounts:
        return None, None

    def _pick(candidates):
        anchored = [price for start, _, price in candidates
                    if 'قیمت' in text[max(0, start - 50):start]]
        if anchored:
            return anchored[0]
        from_prices = [price for start, _, price in candidates
                       if text[max(0, start - 6):start].rstrip().endswith('از')]
        if from_prices:
            return from_prices[0]
        return max(price for _, _, price in candidates)

    def _labelled(index):
        # A label counts only when it is adjacent to the amount: "label:
        # amount" (only spaces/colons/dashes between) or "amount label"
        # (only spaces between). A label sitting next to a DIFFERENT
        # amount must not claim this one.
        start, end, _price = amounts[index]
        before = text[max(0, start - 40):start]
        for label in _SNIPPET_REGULAR_LABELS:
            pos = before.rfind(label)
            if pos >= 0 and re.fullmatch(r'[\s:؛،\-–—]*', before[pos + len(label):]):
                return True
        after = text[end:end + 20]
        for label in _SNIPPET_REGULAR_LABELS:
            pos = after.find(label)
            if pos >= 0 and re.fullmatch(r'\s*', after[:pos]):
                return True
        return False

    labelled = None
    for index, (start, end, price) in enumerate(amounts):
        if _labelled(index):
            labelled = (index, price)
            break
    if labelled is None:
        return _pick(amounts), None
    rest = [item for index, item in enumerate(amounts) if index != labelled[0]]
    if not rest:
        return None, None
    sale = _pick(rest)
    if sale is None or sale >= labelled[1]:
        return _pick(amounts), None
    return sale, labelled[1]


def _tavily_row(result, provider='tavily'):
    if not isinstance(result, dict):
        return None
    title = result.get('title') or ''
    url = result.get('url') or ''
    content = result.get('content') or ''
    if not isinstance(title, str) or not title.strip():
        return None
    if not isinstance(url, str) or not url.startswith('https://'):
        return None
    price, regular = extract_snippet_prices(content)
    if price is None:
        return None
    row = {
        'title': title.strip(),
        'url': url,
        'merchant': '',
        'price': price,
        'currency': 'TMN',
        'provider': provider,
        'verified': 'snippet',  # Price comes from a search snippet, not a fetched page.
        # Step 4: the raw snippet text, so match_rows can read a stated
        # per-unit price ("قیمت هر عدد") from it. Never copied into quotes.
        'snippet': content,
    }
    if regular is not None:
        row['regular_price'] = regular
    return row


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
    rows.extend(_scrape_unpriced_results(
        [(result.get('title') or '', result.get('url') or '') for result in results],
        rows, 'tavily', session=session, sleep=sleep, clock=clock))
    return rows


# ---------------------------------------------------------------------------
# Tavily keyed (same search, the keyed account: 1,000 credits/month, no
# keyless burst cap) + Serper (Google results via the keyed API: 2,500
# one-time queries). Both use the connector surrogate route — the key never
# appears here. Prices still come from snippets and are matched by the same
# deterministic title check; a snippet price is never adopted unverified.
# ---------------------------------------------------------------------------

TAVILY_KEYED_HEADERS = {
    'Content-Type': 'application/json',
    'User-Agent': DESKTOP_UA,
}
SERPER_SEARCH_URL = 'https://google.serper.dev/search'


def fetch_tavily_keyed(query, *, session=None, sleep=time.sleep, clock=time.monotonic):
    """One keyed Tavily search: raw listing rows (unmatched)."""
    if not isinstance(query, str) or not query.strip():
        raise MarketSourceError('Tavily needs a query')
    headers = _surrogate_header('custom.tavily')
    if headers is None:
        raise MarketSourceError('Tavily credential unavailable')
    _keyed_spend_check('tavily_keyed')
    _pacer_wait('tavily_keyed', sleep=sleep, clock=clock)
    session = session or _new_session()
    body = {'query': query.strip() + ' قیمت خرید', 'search_depth': 'basic',
            'max_results': 5, 'include_answer': False}
    _keyed_spend_record('tavily_keyed')
    try:
        response = session.post(TAVILY_SEARCH_URL, json=body,
                                headers={**headers, **TAVILY_KEYED_HEADERS},
                                timeout=(10, 30))
    except Exception as exc:
        raise MarketSourceError(f'Tavily request failed: {exc}') from exc
    _check_throttled('tavily_keyed', response)
    data = _response_json(response)
    results = data.get('results') if isinstance(data, dict) else None
    if not isinstance(results, list):
        raise MarketSourceError('Tavily returned no results list')
    rows = []
    for result in results:
        row = _tavily_row(result, provider='tavily_keyed')
        if row is not None:
            rows.append(row)
    rows.extend(_scrape_unpriced_results(
        [(result.get('title') or '', result.get('url') or '') for result in results],
        rows, 'tavily_keyed', session=session, sleep=sleep, clock=clock))
    return rows


def _serper_row(result):
    if not isinstance(result, dict):
        return None
    title = result.get('title') or ''
    url = result.get('link') or ''
    snippet = result.get('snippet') or ''
    if not isinstance(title, str) or not title.strip():
        return None
    if not isinstance(url, str) or not url.startswith('https://'):
        return None
    price, regular = extract_snippet_prices(snippet)
    if price is None:
        return None
    merchant = ''
    displayed = result.get('displayedLink') or ''
    if isinstance(displayed, str) and displayed.strip():
        merchant = displayed.strip().split(' ')[0].split('/')[0]
    row = {
        'title': title.strip(),
        'url': url,
        'merchant': merchant,
        'price': price,
        'currency': 'TMN',
        'provider': 'serper',
        'verified': 'snippet',  # Price comes from a search snippet, not a fetched page.
        # Step 4: the raw snippet text, so match_rows can read a stated
        # per-unit price ("قیمت هر عدد") from it. Never copied into quotes.
        'snippet': snippet,
    }
    if regular is not None:
        row['regular_price'] = regular
    return row


def fetch_serper(query, *, session=None, sleep=time.sleep, clock=time.monotonic):
    """One keyed Serper (Google) search: raw listing rows (unmatched)."""
    if not isinstance(query, str) or not query.strip():
        raise MarketSourceError('Serper needs a query')
    headers = _surrogate_header('custom.serper')
    if headers is None:
        raise MarketSourceError('Serper credential unavailable')
    _keyed_spend_check('serper')
    _pacer_wait('serper', sleep=sleep, clock=clock)
    session = session or _new_session()
    body = {'q': query.strip() + ' قیمت خرید', 'num': 5, 'gl': 'ir', 'hl': 'fa'}
    _keyed_spend_record('serper')
    try:
        response = session.post(SERPER_SEARCH_URL, json=body,
                                headers={**headers, 'Content-Type': 'application/json',
                                         'User-Agent': DESKTOP_UA},
                                timeout=(10, 30))
    except Exception as exc:
        raise MarketSourceError(f'Serper request failed: {exc}') from exc
    _check_throttled('serper', response)
    data = _response_json(response)
    results = data.get('organic') if isinstance(data, dict) else None
    if not isinstance(results, list):
        raise MarketSourceError('Serper returned no organic results')
    rows = []
    for result in results:
        row = _serper_row(result)
        if row is not None:
            rows.append(row)
    rows.extend(_scrape_unpriced_results(
        [(result.get('title') or '', result.get('link') or '') for result in results],
        rows, 'serper', session=session, sleep=sleep, clock=clock))
    return rows


# ---------------------------------------------------------------------------
# Firecrawl keyless MCP (search via JSON-RPC, no signup, no key).
# Probed live 2026-11-30: plain-JSON replies, no session id needed.
# web[] entries carry title/url/description; the description holds the price.
# Unpublished per-IP daily cap — a bonus source, never a guaranteed quota.
# (Parallel's MCP returns a ~93KB SSE stream that breaks mid-read here —
# probed, not wired; see the sweep log. Exa keyless MCP was 429'd on this
# egress in the Nov 30 sweep, cleared by Dec 1, and wired in step 5.)
# ---------------------------------------------------------------------------

FIRECRAWL_MCP_URL = 'https://mcp.firecrawl.dev/v2/mcp'


def _firecrawl_row(entry):
    if not isinstance(entry, dict):
        return None
    title = entry.get('title') or ''
    url = entry.get('url') or ''
    description = entry.get('description') or ''
    if not isinstance(title, str) or not title.strip():
        return None
    if not isinstance(url, str) or not url.startswith('https://'):
        return None
    price, regular = extract_snippet_prices(description)
    if price is None:
        return None
    row = {
        'title': title.strip(),
        'url': url,
        'merchant': '',
        'price': price,
        'currency': 'TMN',
        'provider': 'firecrawl',
        'verified': 'snippet',  # Price comes from a search snippet, not a fetched page.
        # Step 4: the raw snippet text, so match_rows can read a stated
        # per-unit price ("قیمت هر عدد") from it. Never copied into quotes.
        'snippet': description,
    }
    if regular is not None:
        row['regular_price'] = regular
    return row


def fetch_firecrawl(query, *, session=None, sleep=time.sleep, clock=time.monotonic):
    """One Firecrawl keyless-MCP search: raw listing rows (unmatched)."""
    if not isinstance(query, str) or not query.strip():
        raise MarketSourceError('Firecrawl needs a query')
    _pacer_wait('firecrawl', sleep=sleep, clock=clock)
    result = _mcp_call(FIRECRAWL_MCP_URL, 'firecrawl_search',
                       {'query': query.strip() + ' قیمت خرید', 'limit': 5},
                       session=session)
    text = ''
    for block in result.get('content') or []:
        if (isinstance(block, dict) and block.get('type') == 'text'
                and isinstance(block.get('text'), str)):
            text = block['text']
            break
    if not text:
        raise MarketSourceError('Firecrawl returned no text content')
    try:
        data = json.loads(text)
    except ValueError:
        raise MarketSourceError('Firecrawl returned invalid JSON') from None
    web = ((data.get('data') or {}).get('web') if isinstance(data, dict) else None)
    if not isinstance(web, list):
        raise MarketSourceError('Firecrawl returned no web results')
    rows = []
    for entry in web:
        row = _firecrawl_row(entry)
        if row is not None:
            rows.append(row)
    rows.extend(_scrape_unpriced_results(
        [(entry.get('title') or '', entry.get('url') or '') for entry in web],
        rows, 'firecrawl', session=session, sleep=sleep, clock=clock))
    return rows


# ---------------------------------------------------------------------------
# Exa keyless MCP (search via JSON-RPC, no signup, no key).
# Step 5 (slice 4 §3.1). Re-verified live 2026-12-01: initialize 200 +
# web_search_exa 200 on https://mcp.exa.ai/mcp — the tuna query returns
# real listings with prices in the highlights (vakilco.com 290,000 /
# 279,000; shop.okcs.com 299,000 / 260,130; snappshop.ir). Unpublished
# per-IP daily cap — a bonus source, never a guaranteed quota (it 429'd
# on this egress in the Nov 30 sweep, then cleared). Same _mcp_call
# helper as Firecrawl.
# ---------------------------------------------------------------------------

EXA_MCP_URL = 'https://mcp.exa.ai/mcp'


def _exa_parse_blocks(text):
    """Split an Exa web_search_exa text payload into result dicts.

    The payload is one text block per result: a 'Title: ...' line, a
    'URL: ...' line, then a 'Highlights:' markdown section. Blocks are
    separated by a '---' line (or just by the next 'Title: ' line).
    """
    blocks = []
    if not isinstance(text, str) or not text.strip():
        return blocks
    for chunk in re.split(r'\n(?=Title: )', text):
        chunk = chunk.strip()
        if not chunk.startswith('Title:'):
            continue
        lines = chunk.splitlines()
        title = lines[0][len('Title:'):].strip()
        url = ''
        highlights = ''
        for index, line in enumerate(lines):
            if line.startswith('URL:'):
                url = line[len('URL:'):].strip()
            elif line.startswith('Highlights:'):
                highlights = '\n'.join(lines[index + 1:])
                break
        blocks.append({'title': title, 'url': url, 'highlights': highlights})
    return blocks


def _exa_row(block):
    """Normalise one Exa result block, or None when it is unusable."""
    if not isinstance(block, dict):
        return None
    title = block.get('title') or ''
    url = block.get('url') or ''
    highlights = block.get('highlights') or ''
    if not isinstance(title, str) or not title.strip():
        return None
    if not isinstance(url, str) or not url.startswith('https://'):
        return None
    price, regular = extract_snippet_prices(highlights)
    if price is None:
        return None
    row = {
        'title': title.strip(),
        'url': url,
        'merchant': '',
        'price': price,
        'currency': 'TMN',
        'provider': 'exa',
        'verified': 'snippet',  # Price comes from a search highlight, not a fetched page.
        # Step 4: the raw snippet text, so match_rows can read a stated
        # per-unit price ("قیمت هر عدد") from it. Never copied into quotes.
        'snippet': highlights,
    }
    if regular is not None:
        row['regular_price'] = regular
    return row


def fetch_exa(query, *, session=None, sleep=time.sleep, clock=time.monotonic):
    """One Exa keyless-MCP search: raw listing rows (unmatched)."""
    if not isinstance(query, str) or not query.strip():
        raise MarketSourceError('Exa needs a query')
    _pacer_wait('exa', sleep=sleep, clock=clock)
    result = _mcp_call(EXA_MCP_URL, 'web_search_exa',
                       {'query': query.strip() + ' قیمت خرید', 'numResults': 5},
                       session=session)
    text = ''
    for block in result.get('content') or []:
        if (isinstance(block, dict) and block.get('type') == 'text'
                and isinstance(block.get('text'), str)):
            text = block['text']
            break
    if not text:
        raise MarketSourceError('Exa returned no text content')
    parsed = _exa_parse_blocks(text)
    rows = []
    for block in parsed:
        row = _exa_row(block)
        if row is not None:
            rows.append(row)
    rows.extend(_scrape_unpriced_results(
        [(block['title'], block['url']) for block in parsed],
        rows, 'exa', session=session, sleep=sleep, clock=clock))
    return rows


# ---------------------------------------------------------------------------
# Firecrawl scrape — the Tier-1 check for JS-shell / non-LD+JSON pages.
# Step 5 (slice 4 §3.11). Verified live 2026-12-01: firecrawl_scrape on a
# hyper-bazar product URL returns 200 with rendered markdown carrying the
# prices; same on bonakstar (JS grid) and buskool (JS shell). Digikala
# was probed the same way and FAILED the check: the rendered page is too
# noisy for the extractor (it read 834,210 for a 3,336,840 pack) — scrape
# is NOT wired for Digikala; the Digikala API path stays its source.
# A scraped page is a fetched page, so a scrape row carries
# verified='scraped' (stronger than 'snippet'); the search provider that
# found the URL stays the row's provider, so the trace is complete.
# ---------------------------------------------------------------------------

# Shops whose pages are JS shells (a plain fetch yields no price) and
# whose listings the search providers surface: scrape is their only
# read path. Nothing else is scraped — a search result from any other
# host keeps its snippet price (or no row at all).
FIRECRAWL_SCRAPE_HOSTS = frozenset({'bonakstar.com', 'buskool.com'})
# At most this many scrape calls per search-fetcher call — a scrape is a
# rendered fetch, not a cheap lookup.
FIRECRAWL_SCRAPE_MAX_PER_CALL = 2
# A sale price must sit this close before a strikethrough regular to be
# its pair (the price block is one visual unit on the page).
_SCRAPE_PAIR_WINDOW = 500
_STRIKE_RE = re.compile(r'~~(.*?)~~', re.DOTALL)
_SCRAPE_NUMBER_RE = re.compile(r'[\d۰-۹٠-٩][\d۰-۹٠-٩,\.٬٫\s\u200c\u200d]*')
_CONSUMER_LABEL_RE = re.compile(r'مصرف[ \u200c\u200d]?کننده|قیمت[ \u200c\u200d]?مصرف')


def fetch_firecrawl_scrape(url, *, session=None, sleep=time.sleep,
                           clock=time.monotonic):
    """One Firecrawl scrape of a product page: rendered markdown text.

    The MCP result's text content is a JSON document with a 'markdown'
    key (verified live 2026-12-01 on hyper-bazar, bonakstar, buskool and
    Digikala). Returns the markdown string. Raises MarketSourceError /
    MarketSourceRateLimited on any failure — the caller records it and
    the run carries on without the page.
    """
    if not isinstance(url, str) or not url.startswith('https://'):
        raise MarketSourceError('Firecrawl scrape needs an https URL')
    _pacer_wait('firecrawl_scrape', sleep=sleep, clock=clock)
    result = _mcp_call(FIRECRAWL_MCP_URL, 'firecrawl_scrape',
                       {'url': url, 'formats': ['markdown']},
                       session=session)
    text = ''
    for block in result.get('content') or []:
        if (isinstance(block, dict) and block.get('type') == 'text'
                and isinstance(block.get('text'), str)):
            text = block['text']
            break
    if not text:
        raise MarketSourceError('Firecrawl scrape returned no text content')
    try:
        data = json.loads(text)
        if isinstance(data, dict) and isinstance(data.get('markdown'), str):
            text = data['markdown']
    except ValueError:
        pass
    if not text.strip():
        raise MarketSourceError('Firecrawl scrape returned empty markdown')
    return text


def _scrape_number(raw):
    """One bare number from scraped markdown, in تومان, or None.

    Separators (',', '٬', '٫', '.', half-space) are thousands grouping in
    Persian prices — "290.000" is 290,000, not 290. A value below 1,000
    تومان is a fragment, not a grocery price.
    """
    if not isinstance(raw, str):
        return None
    digits = raw.translate(_FA_DIGITS)
    digits = re.sub(r'[^\d]', '', digits)
    if not digits:
        return None
    price = valid_price_toman(int(digits))
    if price is None or price < _SNIPPET_MIN_PRICE_TOMAN:
        return None
    return price


def _scraped_strikethrough_regular(text):
    """(start, end, regular) of the first strikethrough before-discount price.

    A `~~` segment counts only when it holds a regular label AND exactly
    one number — the label + the strikethrough disambiguate it from any
    other number on the page. The first such segment is the page's own
    product (related products follow it in the markdown).
    """
    for match in _STRIKE_RE.finditer(text):
        segment = match.group(1)
        if not any(label in segment for label in _SNIPPET_REGULAR_LABELS):
            continue
        numbers = _SCRAPE_NUMBER_RE.findall(segment)
        if len(numbers) != 1:
            continue
        regular = _scrape_number(numbers[0])
        if regular is None:
            continue
        return match.start(), match.end(), regular
    return None


def _scraped_discount_pair(text, amounts):
    """(sale, regular) from a stated discount: تخفیف D, then adjacent
    amounts S, R with R - S == D. The arithmetic must match exactly — a
    pair whose difference is not the stated discount is two unrelated
    prices, not a sale/regular pair. The first pair after the first
    تخفیف amount is the page's own product (related products follow).
    """
    discount = None
    discount_pos = None
    for start, _end, price in amounts:
        before = text[max(0, start - 20):start]
        at = before.rfind('تخفیف')
        if at >= 0 and re.fullmatch(r'[\s:؛،\-–—]*', before[at + len('تخفیف'):]):
            discount = price
            discount_pos = start
            break
    if discount is None:
        return None
    for (sale_start, _sale_end, sale), (_reg_start, _reg_end, regular) in zip(amounts, amounts[1:]):
        if sale_start < discount_pos:
            continue
        if sale_start - discount_pos > _SCRAPE_PAIR_WINDOW:
            break
        if regular - sale == discount and regular > sale:
            return sale, regular
    return None


def _scraped_consumer_regular(text):
    """A consumer-labelled amount ("مصرف کننده 290.000"), in تومان.

    Buskool states the shelf price as a bare number after the label — no
    unit attached — so this reads the number directly instead of going
    through the unit-amount list. The label must sit next to the number
    (only spaces/colons between).
    """
    for match in _CONSUMER_LABEL_RE.finditer(text):
        after = text[match.end():match.end() + 30]
        number = re.match(r'[\s:؛،]*([\d۰-۹٠-٩][\d۰-۹٠-٩,\.٬٫\s\u200c\u200d]*)', after)
        if number:
            price = _scrape_number(number.group(1))
            if price is not None:
                return price
    return None


def _scraped_sale_near_price(text, amounts):
    """The sale price among unit-amounts, by the snippet preference:
    an amount near the word قیمت, then an "از X" from-price, otherwise
    the largest amount. (Same preference as extract_snippet_prices.)
    """
    if not amounts:
        return None
    anchored = [price for start, _, price in amounts
                if 'قیمت' in text[max(0, start - 50):start]]
    if anchored:
        return anchored[0]
    from_prices = [price for start, _, price in amounts
                   if text[max(0, start - 6):start].rstrip().endswith('از')]
    if from_prices:
        return from_prices[0]
    return max(price for _, _, price in amounts)


def extract_scraped_prices(markdown):
    """The (sale, regular) prices on one scraped product page, in تومان.

    A scraped page is a whole product page, not a snippet — the snippet
    extractor's "largest amount" fallback misfires on it (related
    products, thresholds, charts: the Digikala probe read 834,210 for a
    3,336,840 pack). So this extractor only returns a price a page
    structure actually states, in rule order:
    1. strikethrough: a `~~` segment holding a regular label and exactly
       one number is the before-discount price; the sale is the nearest
       unit-amount to it (either side — bonakstar prints the regular
       first, then the sale).
    2. discount pair: a stated تخفیف amount D, then adjacent amounts S, R
       with R - S == D.
    3. consumer label: an amount labelled "مصرف کننده" / "قیمت مصرف" is
       the shelf price; the sale is the amount near قیمت.
    Anything else yields (None, None) — no price is ever guessed from a
    bare number on a full page.
    """
    if not isinstance(markdown, str) or not markdown.strip():
        return None, None
    text = markdown.replace('\u200c', '').replace('\u200d', '')
    amounts = _snippet_amounts(text)
    struck = _scraped_strikethrough_regular(text)
    if struck is not None:
        strike_start, strike_end, regular = struck
        nearest = None
        nearest_gap = None
        for start, end, price in amounts:
            gap = strike_start - end if end <= strike_start else start - strike_end
            if gap < 0 or gap > _SCRAPE_PAIR_WINDOW:
                continue
            if nearest_gap is None or gap < nearest_gap:
                nearest = price
                nearest_gap = gap
        if nearest is not None and nearest < regular:
            return nearest, regular
    pair = _scraped_discount_pair(text, amounts)
    if pair is not None:
        return pair
    consumer = _scraped_consumer_regular(markdown)
    if consumer is not None:
        sale = _scraped_sale_near_price(text, amounts)
        if sale is not None and sale < consumer:
            return sale, consumer
    return None, None


def _scrape_price_window(markdown):
    """The price-block window of a scraped page, for match_rows' stated-unit scan.

    The full markdown is never stored; only the ~1.6 KB around the first
    price marker travels as the row's 'snippet' (bonakstar's "هر عدد" line
    sits right there and confirms the pack basis).
    """
    if not isinstance(markdown, str) or not markdown.strip():
        return ''
    text = markdown.replace('\u200c', '').replace('\u200d', '')
    markers = []
    struck = _STRIKE_RE.search(text)
    if struck:
        markers.append(struck.start())
    discount = re.search(r'تخفیف', text)
    if discount:
        markers.append(discount.start())
    consumer = _CONSUMER_LABEL_RE.search(markdown)
    if consumer:
        markers.append(consumer.start())
    if not markers:
        return text[:1600]
    pos = min(markers)
    return text[max(0, pos - 400):pos + 1200]


def _scrape_row(url, title, provider, markdown):
    """One row from a scraped product page, or None when it states no price."""
    sale, regular = extract_scraped_prices(markdown)
    if sale is None:
        return None
    row = {
        'title': title.strip() if isinstance(title, str) else '',
        'url': url,
        'merchant': '',
        'price': sale,
        'currency': 'TMN',
        'provider': provider,
        # A scraped page is a fetched page, not a snippet.
        'verified': 'scraped',
        # Step 4: the price-block window, so match_rows can read a stated
        # per-unit price ("قیمت هر عدد") from it. Never copied into quotes.
        'snippet': _scrape_price_window(markdown),
    }
    if regular is not None:
        row['regular_price'] = regular
    return row


def _scrape_unpriced_results(candidates, rows, provider, *, session=None,
                             sleep=time.sleep, clock=time.monotonic):
    """Scrape JS-shell pages whose search snippet carried no usable price.

    `candidates` is a list of (title, url) pairs from one search call;
    `rows` the rows already built from them. A candidate whose host is in
    FIRECRAWL_SCRAPE_HOSTS and whose URL produced no row gets one
    firecrawl_scrape call; a price read from the rendered markdown
    becomes a row (provider = the search provider, verified='scraped').
    At most 2 scrapes per call; any failure yields no row (fail-closed).
    """
    have = {row.get('url') for row in rows or []}
    extra = []
    scraped = 0
    for title, url in candidates or []:
        if scraped >= FIRECRAWL_SCRAPE_MAX_PER_CALL:
            break
        if not isinstance(url, str) or not url.startswith('https://'):
            continue
        if url in have:
            continue
        host = urllib.parse.urlparse(url).netloc.lower()
        if host.startswith('www.'):
            host = host[4:]
        if host not in FIRECRAWL_SCRAPE_HOSTS:
            continue
        try:
            markdown = fetch_firecrawl_scrape(url, session=session,
                                              sleep=sleep, clock=clock)
        except (MarketSourceError, MarketSourceRateLimited):
            continue
        row = _scrape_row(url, title, provider, markdown)
        if row is None:
            continue
        extra.append(row)
        have.add(url)
        scraped += 1
    return extra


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
    'tavily_keyed': fetch_tavily_keyed,
    'serper': fetch_serper,
    'firecrawl': fetch_firecrawl,
    'exa': fetch_exa,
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
        # A regular price travels with its row, but only when the source
        # actually stated one at or above the listing price: a lower
        # "regular" is not a regular price, and no regular is ever
        # inferred here. Rows without one keep no regular_price key.
        regular = valid_price_toman(row.get('regular_price'))
        if regular is not None and regular < price:
            regular = None
        url = row.get('url') or ''
        if not isinstance(url, str) or not url.startswith('https://'):
            continue
        pack = parse_pack_count(row.get('title') or '')
        if pack is None:
            # Step 4: the title states two different counts — no basis.
            continue
        # Step 4 — carton-vs-unit basis. A stated per-unit price wins over
        # dividing the pack price: when it times the pack to the listing
        # price the basis is confirmed; when it IS the listing price, the
        # listing price is per-unit, so the quote carries the pack-basis
        # reconstruction (stated x pack — the legitimate same-product pack
        # scaling) instead of a price WordPress would divide by the pack.
        # A stated amount matching neither relation, or several different
        # stated amounts, means the basis cannot be determined — drop the
        # row (fail-closed). A regular price on the per-unit basis scales
        # with it; one matching neither basis is dropped, not guessed.
        stated = find_stated_unit_prices(
            (row.get('title') or '') + ' ' + (row.get('snippet') or ''))
        price_basis = 'pack_divided'
        if stated:
            if len(stated) > 1:
                continue
            per_unit = stated.pop()
            if abs(per_unit * pack - price) <= max(pack, round(price * 0.01)):
                price_basis = 'stated_unit'
            elif abs(per_unit - price) <= max(1, round(price * 0.01)):
                pack_price = valid_price_toman(per_unit * pack)
                if pack_price is None:
                    continue
                price = pack_price
                if regular is not None:
                    # The regular comes from the same snippet as the sale
                    # price, so it shares the sale price's basis: per-unit
                    # here, scaled to the pack basis with it. An out-of-
                    # bounds scaled regular is dropped, not guessed.
                    regular = valid_price_toman(regular * pack)
                price_basis = 'stated_unit'
            else:
                continue
        quote = {
            'title': row['title'],
            'url': url,
            'merchant': row.get('merchant') or '',
            'provider': row.get('provider') or '',
            'pack_count': pack,
            'price': price,
            'currency': 'TMN',
            'price_basis': price_basis,
        }
        if regular is not None:
            quote['regular_price'] = regular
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
    if provider == 'tavily_keyed':
        return fetch_tavily_keyed(query, session=session, sleep=sleep, clock=clock)
    if provider == 'serper':
        return fetch_serper(query, session=session, sleep=sleep, clock=clock)
    if provider == 'firecrawl':
        return fetch_firecrawl(query, session=session, sleep=sleep, clock=clock)
    if provider == 'exa':
        return fetch_exa(query, session=session, sleep=sleep, clock=clock)
    if provider == 'emalls':
        return fetch_emalls(query, identity, session=session, sleep=sleep, clock=clock)
    raise MarketSourceError(f'Unknown market source: {provider}')


# ---------------------------------------------------------------------------
# Page-read enrichment (2026-12-03, daily price-check).
#
# The Dec 3 audit's conversion gap: the fan-out produced 33 quotes but only
# 2 carried a regular price. Digikala states one only when the listing is
# discounted (rrp_price > selling_price, already captured above); Torob
# states none anywhere — not in the search API, not in the product-details
# API, not in the page's JSON-LD (AggregateOffer with lowPrice/highPrice
# and per-seller offers, no priceSpecification/SRP). WordPress's Tier-1
# page check therefore returns null for both: Digikala's product page is
# a JS shell with no JSON-LD at all, and Torob's page has several offers
# where Tier 1 demands exactly one. A quote without a stated regular price
# can never be picked (Rule 5), so Digikala/Torob quotes were dead weight.
#
# Owner decision 2026-12-03 (split method): search finds the link, the page
# is read seconds later, and a Digikala/Torob listing page counts as
# current evidence. So the host re-reads the listing itself, seconds after
# the search, through the same data source the page renders from — the
# Digikala discovery search (the page is a JS shell fed by it) or the Torob
# product-details API (the page's __NEXT_DATA__ embeds it) — and confirms
# the SAME item in the SAME form at the SAME price. A confirmed listing
# earns regular_price = its listing price with regular_price_basis
# 'page_listing' and verified='page'. A stated discount beats that: a
# Digikala rrp_price, or a Torob discount_info old price, is kept as the
# regular instead (basis 'stated_rrp' / 'stated_discount').
#
# Nothing is invented: a re-read whose price moved, whose title no longer
# matches the identity, or whose page cannot be read leaves the quote
# without a regular price. The highest seller price on a Torob page is
# NOT a regular price (it is just the most expensive shop) and is never
# used. WordPress's validator accepts a page_listing regular only for
# digikala/torob quotes the host stamped verified='page' — Step 3c still
# requires a stated regular for every other quote.
# ---------------------------------------------------------------------------

TOROB_DETAILS_URL = 'https://api.torob.com/v4/base-product/details/'


def _torob_prk(url):
    """The product key (uuid) in a torob.com/p/<uuid>/ URL, or None."""
    if not isinstance(url, str):
        return None
    match = re.match(r'https://torob\.com/p/([0-9a-f-]{36})/', url)
    return match.group(1) if match else None


def _digikala_id(url):
    """The dkp-<id> in a Digikala product URL, or None."""
    if not isinstance(url, str):
        return None
    match = re.search(r'dkp-(\d+)', url)
    return match.group(1) if match else None


def fetch_torob_details(prk, *, session=None, sleep=time.sleep,
                        clock=time.monotonic):
    """One Torob product-details read: the page's own data source.

    Same Torob pacing as the search (1 request per 45s) and the same
    10-minute cooldown on 429/490 — a details read is a Torob request, so
    it never jumps the queue. Returns {'price': تومان, 'name': title,
    'discount_old_price': تومان|None}. Raises MarketSourceRateLimited on
    throttle, MarketSourceError otherwise.
    """
    if not isinstance(prk, str) or not prk.strip():
        raise MarketSourceError('Torob details needs a product key')
    _pacer_wait('torob', sleep=sleep, clock=clock)
    session = session or _new_session()
    try:
        response = session.get(
            TOROB_DETAILS_URL,
            params={'prk': prk.strip(), 'max_seller_count': 1},
            headers=TOROB_HEADERS, timeout=(10, 30))
    except MarketSourceRateLimited:
        raise
    except Exception as exc:
        raise MarketSourceError(f'Torob details request failed: {exc}') from exc
    _check_throttled('torob', response)
    data = _response_json(response)
    if not isinstance(data, dict):
        raise MarketSourceError('Torob details returned no product')
    price = valid_price_toman(data.get('price'))
    if price is None:
        raise MarketSourceError('Torob details returned no price')
    old = None
    info = data.get('discount_info')
    if isinstance(info, list):
        olds = set()
        for entry in info:
            if not isinstance(entry, dict):
                continue
            for key, value in entry.items():
                if isinstance(value, (int, float)) and any(
                        word in str(key).lower()
                        for word in ('old', 'before', 'regular', 'rrp', 'list')):
                    candidate = valid_price_toman(value)
                    if candidate is not None and candidate >= price:
                        olds.add(candidate)
        if len(olds) == 1:
            old = olds.pop()
    return {'price': price, 'name': data.get('name1') or '',
            'discount_old_price': old}


def _enrich_torob_quote(quote, identity, *, session=None, sleep=time.sleep,
                        clock=time.monotonic):
    """Page-read one Torob quote: confirm the listing, earn its regular."""
    prk = _torob_prk(quote.get('url') or '')
    if prk is None:
        return None
    details = fetch_torob_details(prk, session=session, sleep=sleep, clock=clock)
    if details['price'] != quote.get('price'):
        return None  # Price moved since the search — stale, do not confirm.
    if not title_matches(details['name'], identity):
        return None  # The page is no longer the same item in the same form.
    if details['discount_old_price'] is not None:
        quote['regular_price'] = details['discount_old_price']
        quote['regular_price_basis'] = 'stated_discount'
    else:
        quote['regular_price'] = quote['price']
        quote['regular_price_basis'] = 'page_listing'
    quote['verified'] = 'page'
    return quote


def _enrich_digikala_quotes(quotes, query, *, session=None, sleep=time.sleep,
                            clock=time.monotonic):
    """Page-read Digikala quotes: one re-search confirms every listing.

    The product page is a JS shell fed by the discovery search, so the
    re-search IS the page read. A row whose URL and price still match
    confirms the listing; a row that now carries rrp_price states its
    regular outright. Returns the quotes it enriched.
    """
    wanted = {quote['url']: quote for quote in quotes
              if quote.get('provider') == 'digikala'
              and quote.get('regular_price') is None}
    if not wanted:
        return []
    rows = fetch_digikala(query, session=session, sleep=sleep, clock=clock)
    enriched = []
    for row in rows:
        quote = wanted.get(row.get('url') or '')
        if quote is None or row.get('price') != quote.get('price'):
            continue
        regular = valid_price_toman(row.get('regular_price'))
        if regular is not None and regular >= quote['price']:
            quote['regular_price'] = regular
            quote['regular_price_basis'] = 'stated_rrp'
        else:
            quote['regular_price'] = quote['price']
            quote['regular_price_basis'] = 'page_listing'
        quote['verified'] = 'page'
        enriched.append(quote)
    return enriched


def enrich_quotes_regular_price(quotes, identity, query, *, session=None,
                                sleep=time.sleep, clock=time.monotonic):
    """Earn regular prices for Digikala/Torob quotes by re-reading the page.

    Only quotes without a regular price are touched, and only the cheapest
    Torob quote per identity (one Torob details read costs a 45s pacing
    slot; the pick uses the cheapest anyway). A throttled or failed
    page read returns the error string instead of raising — the quote
    simply keeps no regular price and the run continues. Returns
    (enriched_count, error_or_None).
    """
    pending = [q for q in quotes if q.get('regular_price') is None]
    if not pending:
        return 0, None
    enriched = 0
    # Promotion-gap fix (2026-12-05, Step-2 slice 1): a failed Digikala
    # page read must not veto the Torob read below — one down source
    # never blocks the others (the supplement's own rule). Remember the
    # first error and keep going; it is reported, not raised.
    error = None
    torob = sorted((q for q in pending if q.get('provider') == 'torob'),
                   key=lambda q: (q['price'], q['url']))
    digikala = [q for q in pending if q.get('provider') == 'digikala']
    if digikala:
        try:
            enriched += len(_enrich_digikala_quotes(
                digikala, query, session=session, sleep=sleep, clock=clock))
        except MarketSourceRateLimited as exc:
            error = f'digikala page read rate_limited: {exc}'
        except MarketSourceError as exc:
            error = f'digikala page read failed: {exc}'
    if torob:
        try:
            if _enrich_torob_quote(torob[0], identity, session=session,
                                   sleep=sleep, clock=clock) is not None:
                enriched += 1
        except MarketSourceRateLimited as exc:
            if error is None:
                error = f'torob page read rate_limited: {exc}'
        except MarketSourceError as exc:
            if error is None:
                error = f'torob page read failed: {exc}'
    return enriched, error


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
    # Daily price-check (2026-12-03): Digikala/Torob quotes earn their
    # regular price by re-reading the listing page seconds later (see
    # enrich_quotes_regular_price). A failed or throttled page read is
    # per-product data, never an exception — the quote simply keeps no
    # regular price and the run continues with the other sources.
    enriched, page_error = enrich_quotes_regular_price(
        quotes, identity, query, session=session, sleep=sleep, clock=clock)
    if page_error is not None:
        errors.setdefault('page_read', page_error)
    return {'found': bool(quotes), 'quotes': quotes, 'errors': errors,
            'page_read_enriched': enriched}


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
