"""Webhook guard: only a Railway copy with TELEGRAM_WEBHOOK_REGISTER=1 may
call Telegram setWebhook. The VM host (RAILWAY_ENVIRONMENT=muse-vm) points
Telegram at the ngrok tunnel from its launcher; without the guard the two
copies fight over the webhook on every request and restart."""

import os
import unittest
from unittest.mock import patch

import app
from app import register_telegram_webhook, telegram_webhook_registration_allowed


def _env(**overrides):
    env = {
        "RAILWAY_ENVIRONMENT": "production",
        "TELEGRAM_WEBHOOK_REGISTER": "1",
        "RAILWAY_PUBLIC_DOMAIN": "wholesale-project-staging-staging.up.railway.app",
        "TELEGRAM_WEBHOOK_SECRET": "s" * 40,
    }
    env.update(overrides)
    return {k: v for k, v in env.items() if v is not None}


class WebhookGuardTest(unittest.TestCase):
    def test_vm_host_never_registers(self):
        with patch.dict(os.environ, _env(RAILWAY_ENVIRONMENT="muse-vm"), clear=True):
            self.assertFalse(telegram_webhook_registration_allowed())

    def test_railway_without_flag_never_registers(self):
        with patch.dict(
            os.environ, _env(TELEGRAM_WEBHOOK_REGISTER=None), clear=True
        ):
            self.assertFalse(telegram_webhook_registration_allowed())

    def test_railway_with_flag_registers(self):
        with patch.dict(os.environ, _env(), clear=True):
            self.assertTrue(telegram_webhook_registration_allowed())

    def test_staging_with_flag_registers(self):
        with patch.dict(
            os.environ, _env(RAILWAY_ENVIRONMENT="staging"), clear=True
        ):
            self.assertTrue(telegram_webhook_registration_allowed())

    def test_flag_off_blocks(self):
        with patch.dict(
            os.environ, _env(TELEGRAM_WEBHOOK_REGISTER="0"), clear=True
        ):
            self.assertFalse(telegram_webhook_registration_allowed())

    def test_no_env_blocks(self):
        with patch.dict(os.environ, {}, clear=True):
            self.assertFalse(telegram_webhook_registration_allowed())

    def test_blocked_register_makes_no_network_call(self):
        with patch.dict(
            os.environ, _env(RAILWAY_ENVIRONMENT="muse-vm"), clear=True
        ):
            with patch.object(app.requests, "post") as post:
                self.assertTrue(register_telegram_webhook())
                post.assert_not_called()

    def test_allowed_register_calls_set_webhook(self):
        with patch.dict(os.environ, _env(), clear=True):
            with patch.object(app, "BOT_TOKEN", "test-token"):
                with patch.object(app.requests, "post") as post:
                    post.return_value.status_code = 200
                    post.return_value.json.return_value = {"ok": True}
                    self.assertTrue(register_telegram_webhook())
                    called_urls = [c.args[0] for c in post.call_args_list]
                    self.assertTrue(
                        any("setWebhook" in u for u in called_urls),
                        f"setWebhook not called: {called_urls}",
                    )


if __name__ == "__main__":
    unittest.main()
