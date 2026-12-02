"""Grounded market search batch driver (host side, model transport only).

WordPress owns the workflow, the validation and the store; this module only
turns a list of product identities into grounded prompts (5 per prompt, the
config knob), runs them through :func:`catalog.gemini.grounded_generate`,
and extracts per-product results plus grounding citations from the raw
response. No WordPress calls, no state beyond the router's quota ledger
and result cache.

Free-tier finding (live probe 2026-11-30, project's own key): only
gemini-2.5-flash grounds on the free tier — Gemini 3+ models return 429
with search enabled, gemini-2.5-flash-lite 404s for this project. The
model is config (GOOGLE_FREE_MARKET_MODELS), not a hardcoded fact.
"""
import json

from catalog.gemini import GeminiError, MARKET_GROUNDED_MODEL, _array, grounded_generate
from catalog.google_quota import QuotaDeferred

MARKET_BATCH_SIZE = 5
MARKET_SEARCH_MODEL = MARKET_GROUNDED_MODEL
# Hosts the model uses for grounding citations that are NOT the real page:
# a redirect token that must be resolved to the shop URL before storing.
MARKET_GROUNDING_REDIRECT_HOSTS = ('vertexaisearch.cloud.google.com',)


def resolve_grounding_url(url, session=None):
    """Follow a grounding-redirect URL to the real shop page (max 5 hops).

    The model sometimes cites a vertexaisearch grounding-api-redirect link
    instead of the shop page itself. That token URL must never be stored:
    resolve it (Location header, no redirect following) and return the
    real https URL, or None when it does not resolve. Non-redirect URLs
    pass through untouched (no fetch). ``session`` is a requests session;
    without one the URL is returned as-is for the caller to resolve.
    """
    if session is None:
        return url
    host = url.split('://', 1)[-1].split('/', 1)[0].lower()
    if host not in MARKET_GROUNDING_REDIRECT_HOSTS:
        return url
    current = url
    for _ in range(5):
        try:
            response = session.get(current, allow_redirects=False,
                                   timeout=(10, 30), stream=True)
            try:
                status = response.status_code
                location = (response.headers or {}).get('location') \
                    or (response.headers or {}).get('Location')
            finally:
                response.close()
        except Exception:
            return None
        if status in (301, 302, 303, 307, 308):
            if not isinstance(location, str) or not location.startswith('https://'):
                return None
            current = location
            continue
        return current if status == 200 else None
    return None


def market_search_identity(name, *, brand='', variant='', size='', pack_count=0):
    """Build one search identity from the caller's product facts.

    ``size`` is a display string such as '500 گرم' or '1 لیتر';
    ``pack_count`` is the units per pack (0 when unknown). The prompt
    carries the identity verbatim — nothing here is a price, and no price
    is ever invented: a product the model cannot find on a real page
    comes back as a null result.
    """
    if not isinstance(name, str) or not name.strip():
        raise GeminiError('Market search identity needs a product name')
    identity = {'name': name.strip()}
    for key, value in (('brand', brand), ('variant', variant), ('size', size)):
        if isinstance(value, str) and value.strip():
            identity[key] = value.strip()
    if isinstance(pack_count, int) and pack_count > 0:
        identity['pack_count'] = pack_count
    return identity


def build_market_search_prompt(identities):
    """Build one grounded prompt for a batch of product identities.

    Same query pattern as the Tavily discovery query (identity terms +
    sizes + 'قیمت خرید'): the model searches Persian retail/wholesale
    shops and returns one JSON record per product, each price tied to a
    cited page. "If you cannot find a price on a real page, return null
    for that product" — a null is a valid result, an invented price is
    never acceptable.
    """
    if not identities:
        raise GeminiError('Market search needs at least one product')
    lines = [
        'Find the current retail (regular/shelf) price of each product below on a real Persian web shop page.',
        'Search the web for each product. Use only prices shown on a real page you cite.',
        'If you cannot find a price on a real page, return null for that product — never guess or invent a price.',
        'Return a JSON array with one record per product, in order:',
        '[{"product_index": 0, "title": "<title as listed on the source page>", "url": "<https URL of the page>",',
        '  "merchant": "<shop name or host>", "price": <current listing price as a number>,',
        '  "regular_price": <shelf price before discount as a number, or null when the page shows no discount>,',
        '  "currency": "TMN" for تومان or "IRR" for ریال, "pack_count": <units in the listed pack>}]',
        'A record with "title": null and "url": null means no price was found for that product.',
        'Return the real shop page URL (the page itself), never a google.com or vertexaisearch redirect link.',
        'The listed pack must be the same product in the same size and the same pack count as asked; a different size, brand or pack is not a match.',
        'Products:',
    ]
    for index, identity in enumerate(identities):
        if not isinstance(identity, dict) or not str(identity.get('name') or '').strip():
            raise GeminiError('Market search identity needs a product name')
        parts = [str(identity['name']).strip()]
        for key in ('brand', 'variant', 'size'):
            if str(identity.get(key) or '').strip():
                parts.append(str(identity[key]).strip())
        query = ' '.join(parts) + ' قیمت خرید'
        pack = identity.get('pack_count')
        pack_text = f' (pack of {int(pack)} units)' if isinstance(pack, int) and pack > 0 else ''
        lines.append(f'{index}. {query}{pack_text}')
    return '\n'.join(lines)


def extract_grounding_citations(response):
    """Collect the web citations the model grounded on, in citation order."""
    citations = []
    seen = set()
    try:
        candidates = response.get('candidates') or []
        metadata = candidates[0].get('groundingMetadata') or {}
    except (AttributeError, IndexError, KeyError, TypeError):
        return citations
    for chunk in metadata.get('groundingChunks') or []:
        web = chunk.get('web') if isinstance(chunk, dict) else None
        if not isinstance(web, dict):
            continue
        uri = web.get('uri') or ''
        title = web.get('title') or ''
        if isinstance(uri, str) and uri.startswith('https://') and uri not in seen:
            seen.add(uri)
            citations.append({'uri': uri, 'title': title if isinstance(title, str) else ''})
    return citations


def parse_market_search_response(response, identities, session=None):
    """Extract per-product results + grounding citations from a raw response.

    Returns a list with one entry per identity: {'product_index', 'found',
    'quote' | None, 'grounding': {'uris': [...], 'titles': [...]}}. A
    model record is kept only when it names a product_index in range and
    carries a usable https URL; a grounding-redirect URL is resolved to
    the real shop page first (``session``), and dropped when it does not
    resolve. Every price the caller stores must still pass WordPress-side
    deterministic validation — nothing here is trusted.
    """
    if not isinstance(response, dict):
        raise GeminiError('Gemini returned an invalid response')
    candidates = response.get('candidates')
    if not isinstance(candidates, list) or len(candidates) != 1:
        raise GeminiError('Gemini grounded response was incomplete or ambiguous')
    candidate = candidates[0]
    if candidate.get('finishReason') not in ('STOP', None):
        raise GeminiError('Gemini grounded response was incomplete')
    parts = (candidate.get('content') or {}).get('parts') or []
    text = ''.join(part.get('text') or '' for part in parts if isinstance(part, dict))
    if not text.strip():
        raise GeminiError('Gemini grounded response was empty')
    records = _array(text)
    by_index = {}
    for record in records:
        if not isinstance(record, dict):
            continue
        index = record.get('product_index')
        if type(index) is not int or not 0 <= index < len(identities):
            continue
        by_index.setdefault(index, record)
    citations = extract_grounding_citations(response)
    grounded = bool((candidate.get('groundingMetadata') or {}).get('groundingChunks'))
    results = []
    for index, identity in enumerate(identities):
        record = by_index.get(index)
        quote = None
        if isinstance(record, dict) and isinstance(record.get('url'), str) \
                and record['url'].startswith('https://'):
            resolved = resolve_grounding_url(record['url'], session)
            if resolved is not None:
                quote = {
                    'title': record.get('title') if isinstance(record.get('title'), str) else None,
                    'url': resolved,
                    'merchant': record.get('merchant') if isinstance(record.get('merchant'), str) else None,
                    'price': record.get('price'),
                    'regular_price': record.get('regular_price'),
                    'currency': record.get('currency') if isinstance(record.get('currency'), str) else None,
                    'pack_count': record.get('pack_count') if type(record.get('pack_count')) is int else None,
                }
        results.append({
            'product_index': index,
            'identity': identity,
            'found': quote is not None,
            'quote': quote,
            'grounded': grounded,
            'grounding': {
                'uris': [item['uri'] for item in citations],
                'titles': [item['title'] for item in citations],
            },
        })
    return results


def search_market_batch(identities, *, session=None, api_key=None, model=None):
    """Run one grounded prompt for a batch of identities; return parsed results.

    Raises GeminiError on model failure and QuotaDeferred when the router
    has no budget left (the caller stops the run and retries tomorrow).
    """
    prompt = build_market_search_prompt(identities)
    response = grounded_generate(prompt, session=session, api_key=api_key,
                                 model=model or MARKET_SEARCH_MODEL)
    return parse_market_search_response(response, identities, session=session)


def search_market_products(identities, *, batch_size=MARKET_BATCH_SIZE,
                           session=None, api_key=None, model=None):
    """Run the grounded search over all identities, ``batch_size`` per prompt.

    Returns the concatenated per-product results in identity order. Stops
    at the first QuotaDeferred / GeminiError — the caller retries the
    remaining identities tomorrow; a partial pass never pretends to be full.
    """
    if not isinstance(batch_size, int) or batch_size < 1 or batch_size > 10:
        raise GeminiError('Market search batch size must be 1..10')
    results = []
    for start in range(0, len(identities), batch_size):
        results.extend(search_market_batch(identities[start:start + batch_size],
                                          session=session, api_key=api_key, model=model))
    return results
