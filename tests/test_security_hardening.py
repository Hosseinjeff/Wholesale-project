"""Security-audit fixes: desk auth, health disclosure, body-size bound,
and static guards for the WordPress/legacy-shop changes (no PHP on this
host, so those are locked in by source assertions and run for real in the
PHP harness on the staging host).
Run from tests/:  PYTHONPATH=..:. python3 -m unittest test_security_hardening
"""
import os
import unittest
from pathlib import Path
from unittest.mock import patch

try:
    import app as app_module
    from app import app
    HAS_FLASK = True
except ImportError:  # Flask is not installed on the dev VM; the static
    HAS_FLASK = False  # guards below still run, app tests run on Railway/CI.

ROOT = Path(__file__).resolve().parent.parent
SECRET = "synthetic-shop-secret-for-tests-0123456789"


@unittest.skipUnless(HAS_FLASK, "flask not installed")
class DeskRefreshAuthTests(unittest.TestCase):
    def setUp(self):
        self.client = app.test_client()
        patches = [
            patch.object(app_module, "ensure_telegram_webhook"),
            patch.object(app_module, "_start_pipeline_worker"),
            patch("catalog.state.wordpress_state", return_value=False),
            patch.dict(os.environ, {"SHOP_NOTIFY_SECRET": SECRET}),
        ]
        for item in patches:
            item.start()
            self.addCleanup(item.stop)

    def test_desk_refresh_requires_shop_token(self):
        self.assertEqual(self.client.post("/desk/refresh").status_code, 401)
        wrong = self.client.post(
            "/desk/refresh", headers={"X-Shop-Token": "wrong"})
        self.assertEqual(wrong.status_code, 401)

    def test_desk_refresh_with_token_reaches_handler(self):
        with patch.object(app_module, "USE_SHEETS", False):
            result = self.client.post(
                "/desk/refresh", headers={"X-Shop-Token": SECRET})
        # Auth passed; the handler then reports the unconfigured writer.
        self.assertEqual(result.status_code, 503)


@unittest.skipUnless(HAS_FLASK, "flask not installed")
class HealthAndBodyLimitTests(unittest.TestCase):
    def setUp(self):
        self.client = app.test_client()

    def test_detailed_health_discloses_only_liveness(self):
        result = self.client.get("/health/detailed")
        self.assertEqual(result.status_code, 200)
        self.assertEqual(set(result.json), {"status", "timestamp"})

    def test_max_content_length_is_bounded(self):
        self.assertEqual(app.config["MAX_CONTENT_LENGTH"], 16 * 1024 * 1024)

    def test_oversized_body_is_rejected(self):
        with patch.object(app_module, "ensure_telegram_webhook"), \
                patch.object(app_module, "_start_pipeline_worker"), \
                patch("catalog.state.wordpress_state", return_value=False), \
                patch.dict(app.config, {"MAX_CONTENT_LENGTH": 1024}):
            result = self.client.post(
                "/api/cart", data=b"x" * 4096,
                content_type="application/json")
        self.assertEqual(result.status_code, 413)


class StaticGuardTests(unittest.TestCase):
    def source(self, relative):
        return (ROOT / relative).read_text(encoding="utf-8")

    def test_sync_endpoint_is_header_only_and_fail_closed(self):
        sync = self.source("shop-wp/molavi-shop/includes/sync.php")
        self.assertNotIn("$payload['token'] ?? ''", sync)
        self.assertIn("strlen($secret) < 32", sync)
        self.assertIn("HTTP_X_SHOP_TOKEN", sync)
        self.assertIn("rate_limited", sync)

    def test_order_handoff_requires_https_without_redirects(self):
        handoff = self.source("shop-wp/molavi-shop/includes/order-handoff.php")
        self.assertIn("wp_safe_remote_post", handoff)
        self.assertIn("'redirection' => 0", handoff)
        self.assertIn("PHP_URL_SCHEME) !== 'https'", handoff)

    def test_ai_confirmations_bridge_requires_https(self):
        bridge = self.source(
            "shop-wp/molavi-shop/runtime-host/molavi-domain-ai-confirmations.php")
        self.assertIn("PHP_URL_SCHEME) !== 'https'", bridge)
        self.assertIn("CURLOPT_FOLLOWLOCATION => false", bridge)

    def test_owner_dashboard_links_are_scheme_guarded(self):
        dashboard = self.source("shop-wp/molavi-shop/includes/owner-dashboard.js")
        self.assertIn("httpsUrl(row.evidence?.supplier_post_url)", dashboard)
        self.assertIn("sameOriginUrl(product.listing.edit_url)", dashboard)
        self.assertIn("sameOriginUrl(hooks.pageUrls[key])", dashboard)

    def test_legacy_shop_reset_and_smtp_fail_closed(self):
        accounts = self.source("shop/accounts.php")
        self.assertNotIn("HTTP_HOST", accounts)
        self.assertIn("shop_public_base() === ''", accounts)
        recover = self.source("shop/recover.php")
        self.assertIn("$_POST['reset']", recover)
        mail = self.source("shop/mail.php")
        self.assertIn("!in_array($encryption, ['ssl', 'starttls'], true)", mail)


if __name__ == "__main__":
    unittest.main()
