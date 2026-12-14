import os
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

import app
from catalog.durable import Handoffs, JobConflict

SECRET = 'configured-webhook-secret-0123456789'
HEADERS = {'X-Telegram-Bot-Api-Secret-Token': SECRET}
OPERATOR = 288165176


class SupplierChannelQueueTests(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.path = str(Path(self.tmp.name) / 'pipeline.sqlite')
        self.queue = Handoffs(self.path)

    def test_evidenced_channels_are_seeded_approved(self):
        approved = {row['channel_key']: row for row in self.queue.approved_supplier_channels()}
        self.assertEqual(set(approved), {'telegram:bonakdarjavan', 'telegram:top_shop_rahimi',
                                         'telegram:nobelshop118'})
        for row in approved.values():
            self.assertEqual(row['seed_source'], 'evidence-seed')
            self.assertEqual(row['state'], 'approved')
        self.assertEqual(self.queue.pending_supplier_channels(), [])

    def test_seed_is_idempotent_and_never_overwrites_a_rejection(self):
        sighting = self.queue.record_supplier_channel_sighting(
            'telegram', username='bonakdarjavan', title='بنکدار جوان', chat_id=-1001, now=1000)
        self.assertFalse(sighting['quarantined'])
        self.assertEqual(sighting['chat_id'], '-1001')
        result = self.queue.resolve_supplier_channel(
            'telegram:bonakdarjavan', expected_revision=sighting['revision'],
            approve=False, actor_id='wp:7')
        self.assertEqual(result['state'], 'rejected')
        # Re-seeding (new process / explicit call) must not resurrect it.
        self.queue.seed_supplier_channels(now=2000)
        reopened = Handoffs(self.path)
        self.assertNotIn('telegram:bonakdarjavan',
                         {row['channel_key'] for row in reopened.approved_supplier_channels()})
        again = reopened.record_supplier_channel_sighting(
            'telegram', username='bonakdarjavan', chat_id=-1001, now=3000)
        self.assertTrue(again['quarantined'])
        self.assertEqual(again['state'], 'rejected')
        self.assertEqual(again['quarantined_count'], 1)

    def test_unknown_channel_is_pending_then_approved_passes(self):
        first = self.queue.record_supplier_channel_sighting(
            'telegram', username='New_Shop', title='New Shop', chat_id=-2002,
            sample_url='https://t.me/new_shop/5', now=1000)
        self.assertTrue(first['quarantined'])
        self.assertEqual(first['channel_key'], 'telegram:new_shop')
        self.assertEqual(first['state'], 'pending')
        self.assertEqual(first['sample_url'], 'https://t.me/new_shop/5')
        second = self.queue.record_supplier_channel_sighting(
            'telegram', username='new_shop', chat_id=-2002, now=1001)
        self.assertEqual(second['quarantined_count'], 2)
        self.assertEqual(second['revision'], 2)
        pending = self.queue.pending_supplier_channels()
        self.assertEqual([row['channel_key'] for row in pending], ['telegram:new_shop'])
        self.queue.resolve_supplier_channel('telegram:new_shop', expected_revision=2,
                                            approve=True, actor_id='wp:7')
        third = self.queue.record_supplier_channel_sighting(
            'telegram', username='new_shop', chat_id=-2002, now=1002)
        self.assertFalse(third['quarantined'])
        self.assertEqual(third['seen_count'], 3)
        self.assertEqual(self.queue.pending_supplier_channels(), [])

    def test_private_channel_without_username_keys_by_chat_id(self):
        sighting = self.queue.record_supplier_channel_sighting(
            'bale', username='', title='Private', chat_id=777, now=1000)
        self.assertEqual(sighting['channel_key'], 'bale:chat:777')
        self.assertTrue(sighting['quarantined'])

    def test_unidentified_channel_quarantines_without_a_record(self):
        sighting = self.queue.record_supplier_channel_sighting(
            'telegram', username='', title='No identity', chat_id=None, now=1000)
        self.assertTrue(sighting['quarantined'])
        self.assertEqual(sighting['state'], 'unidentified')
        self.assertEqual(self.queue.pending_supplier_channels(), [])

    def test_username_bound_to_another_chat_is_a_different_channel(self):
        self.queue.record_supplier_channel_sighting(
            'telegram', username='bonakdarjavan', chat_id=-1001, now=1000)
        impostor = self.queue.record_supplier_channel_sighting(
            'telegram', username='bonakdarjavan', chat_id=-9999, now=1001)
        self.assertTrue(impostor['quarantined'])
        self.assertEqual(impostor['channel_key'], 'telegram:chat:-9999')
        self.assertEqual(impostor['state'], 'pending')

    def test_resolve_revision_conflict_and_retry_receipt(self):
        self.queue.record_supplier_channel_sighting(
            'telegram', username='new_shop', chat_id=-2002, now=1000)
        with self.assertRaises(JobConflict):
            self.queue.resolve_supplier_channel('telegram:new_shop', expected_revision=9,
                                                approve=True, actor_id='wp:7')
        result = self.queue.resolve_supplier_channel(
            'telegram:new_shop', expected_revision=1, approve=True, actor_id='wp:7')
        self.assertEqual(result['revision'], 2)
        retry = self.queue.resolve_supplier_channel(
            'telegram:new_shop', expected_revision=1, approve=True, actor_id='wp:7')
        self.assertTrue(retry['already_done'])
        # Revoke, then a stale retry of the earlier approval must not replay.
        self.queue.resolve_supplier_channel('telegram:new_shop', expected_revision=2,
                                            approve=False, actor_id='wp:7')
        with self.assertRaises(JobConflict):
            self.queue.resolve_supplier_channel('telegram:new_shop', expected_revision=1,
                                                approve=True, actor_id='wp:7')


class SupplierChannelGateTests(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.queue = Handoffs(str(Path(self.tmp.name) / 'pipeline.sqlite'))
        self.queued = []
        self.notices = []

    def post(self, update, channel='telegram', queue='queue', env_extra=None):
        env = {'TELEGRAM_WEBHOOK_SECRET': SECRET, 'BALE_WEBHOOK_SECRET': SECRET,
               'TELEGRAM_OPERATOR_CHAT_IDS': str(OPERATOR),
               'BALE_OPERATOR_CHAT_IDS': str(OPERATOR)}
        env.update(env_extra or {})
        path = '/webhook' if channel == 'telegram' else '/bale/webhook'
        headers = HEADERS if channel == 'telegram' else {'X-Bale-Webhook-Secret': SECRET}
        with patch.object(app, 'ensure_telegram_webhook'), \
                patch.object(app, 'USE_SHEETS', False), \
                patch.object(app, 'handoff_queue',
                             return_value=self.queue if queue == 'queue' else queue), \
                patch.object(app, 'enqueue_message',
                             side_effect=lambda data: self.queued.append(data) or True), \
                patch.object(app, 'send_chat_text',
                             side_effect=lambda chat_id, text, channel=None, reply_markup=None:
                             self.notices.append((chat_id, text, channel))), \
                patch.dict(os.environ, env):
            return app.app.test_client().post(path, json=update, headers=headers)

    @staticmethod
    def channel_post(username='unknown_shop', chat_id=-3003):
        return {'channel_post': {'message_id': 10, 'date': 1700000000, 'text': 'Item 1000',
                                 'chat': {'id': chat_id, 'type': 'channel',
                                          'title': 'Unknown', 'username': username}}}

    def test_unknown_channel_post_is_quarantined_not_enqueued(self):
        response = self.post(self.channel_post())
        self.assertEqual(response.status_code, 200)
        self.assertEqual(response.get_json()['status'], 'quarantined')
        self.assertEqual(self.queued, [])
        self.assertEqual(self.notices, [])  # never reply into the channel
        pending = self.queue.pending_supplier_channels()
        self.assertEqual([row['channel_key'] for row in pending], ['telegram:unknown_shop'])
        self.assertEqual(pending[0]['quarantined_count'], 1)
        self.assertEqual(pending[0]['sample_url'], 'https://t.me/unknown_shop/10')

    def test_approved_channel_post_passes(self):
        response = self.post(self.channel_post(username='bonakdarjavan', chat_id=-1001))
        self.assertEqual(response.get_json()['status'], 'success')
        self.assertEqual(len(self.queued), 1)
        self.assertEqual(self.queued[0]['channel_username'], '@bonakdarjavan')

    def test_rejected_channel_post_is_quarantined(self):
        self.post(self.channel_post())
        pending = self.queue.pending_supplier_channels()[0]
        self.queue.resolve_supplier_channel(pending['channel_key'],
                                            expected_revision=pending['revision'],
                                            approve=False, actor_id='wp:7')
        response = self.post(self.channel_post())
        self.assertEqual(response.get_json()['status'], 'quarantined')
        self.assertEqual(response.get_json()['channel_state'], 'rejected')
        self.assertEqual(self.queued, [])

    def test_forward_from_unknown_channel_quarantines_and_notifies_operator(self):
        response = self.post({'message': {
            'message_id': 11, 'date': 1700000000, 'text': 'Item 1000',
            'chat': {'id': OPERATOR, 'type': 'private'}, 'from': {'id': OPERATOR},
            'forward_origin': {'type': 'channel', 'date': 1699999000, 'message_id': 5,
                               'chat': {'id': -3003, 'type': 'channel',
                                        'title': 'Unknown', 'username': 'unknown_shop'}}}})
        self.assertEqual(response.get_json()['status'], 'quarantined')
        self.assertEqual(self.queued, [])
        self.assertEqual(len(self.notices), 1)
        self.assertEqual(self.notices[0][0], OPERATOR)
        self.assertIn('این کانال هنوز تأیید نشده', self.notices[0][1])
        self.assertIn('@unknown_shop', self.notices[0][1])

    def test_owner_direct_text_and_user_forward_pass(self):
        direct = self.post({'message': {'message_id': 12, 'text': 'price note',
                                        'chat': {'id': OPERATOR, 'type': 'private'},
                                        'from': {'id': OPERATOR}}})
        self.assertEqual(direct.get_json()['status'], 'success')
        user_forward = self.post({'message': {
            'message_id': 13, 'date': 1700000000, 'text': 'Item 1000',
            'chat': {'id': OPERATOR, 'type': 'private'}, 'from': {'id': OPERATOR},
            'forward_origin': {'type': 'user', 'date': 1699999000,
                               'sender_user': {'id': 55, 'first_name': 'Seller'}}}})
        self.assertEqual(user_forward.get_json()['status'], 'success')
        self.assertEqual(len(self.queued), 2)

    def test_bale_unknown_channel_forward_is_quarantined(self):
        response = self.post({'message': {
            'message_id': 14, 'date': 1700000000, 'text': 'Item 1000',
            'chat': {'id': OPERATOR, 'type': 'private'}, 'from': {'id': OPERATOR},
            'forward_from_chat': {'id': 888, 'type': 'channel',
                                  'title': 'Bale Shop', 'username': 'bale_shop'},
            'forward_from_message_id': 3}}, channel='bale')
        self.assertEqual(response.get_json()['status'], 'quarantined')
        self.assertEqual(self.queued, [])
        self.assertEqual([row['channel_key'] for row in self.queue.pending_supplier_channels()],
                         ['bale:bale_shop'])
        self.assertEqual(len(self.notices), 1)

    @staticmethod
    def forward(extra, channel='telegram'):
        message = {'message_id': 20, 'date': 1700000000, 'text': 'Item 1000',
                   'chat': {'id': OPERATOR, 'type': 'private'}, 'from': {'id': OPERATOR}}
        message.update(extra)
        return {'message': message}

    def test_legacy_forward_from_chat_any_type_is_gated(self):
        for chat_type in ('channel', 'group', 'supergroup'):
            with self.subTest(chat_type=chat_type):
                response = self.post(self.forward({
                    'forward_from_chat': {'id': -4004, 'type': chat_type,
                                          'title': 'Legacy Shop', 'username': 'legacy_shop'},
                    'forward_from_message_id': 7, 'forward_date': 1699999000}))
                self.assertEqual(response.get_json()['status'], 'quarantined')
                self.assertEqual(self.queued, [])
        pending = self.queue.pending_supplier_channels()
        self.assertEqual([row['channel_key'] for row in pending], ['telegram:legacy_shop'])
        self.assertEqual(pending[0]['chat_id'], '-4004')
        self.assertEqual(pending[0]['sample_url'], 'https://t.me/legacy_shop/7')

    def test_unknown_or_malformed_forward_origin_quarantines(self):
        cases = [
            {'forward_origin': {'type': 'mystery', 'date': 1699999000}},
            {'forward_origin': {'date': 1699999000}},
            {'forward_origin': {}},
            {'forward_origin': 'channel'},
            {'forward_origin': {'type': 'user', 'date': 1699999000}},
            {'forward_origin': {'type': 'user', 'sender_user': {'first_name': 'No Id'}}},
            {'forward_origin': {'type': 'hidden_user', 'date': 1699999000}},
            {'forward_origin': {'type': 'channel', 'date': 1699999000}},
            {'forward_from_chat': {}},
            {'forward_from_chat': 'legacy_shop'},
            {'forward_from': {}},
            {'forward_date': 1699999000},
        ]
        for extra in cases:
            with self.subTest(extra=extra):
                response = self.post(self.forward(extra))
                self.assertEqual(response.get_json()['status'], 'quarantined')
                self.assertEqual(response.get_json()['channel_state'], 'unidentified')
        self.assertEqual(self.queued, [])
        self.assertEqual(self.queue.pending_supplier_channels(), [])

    def test_positive_user_and_hidden_user_forwards_pass(self):
        cases = [
            {'forward_origin': {'type': 'hidden_user', 'date': 1699999000,
                                'sender_user_name': 'Seller'}},
            {'forward_from': {'id': 55, 'first_name': 'Seller'}, 'forward_date': 1699999000},
            {'forward_sender_name': 'Seller', 'forward_date': 1699999000},
            # Empty legacy chat marker with a positive user origin is a user forward.
            {'forward_from_chat': {}, 'forward_from': {'id': 55, 'first_name': 'Seller'}},
        ]
        for extra in cases:
            with self.subTest(extra=extra):
                response = self.post(self.forward(extra))
                self.assertEqual(response.get_json()['status'], 'success')
        self.assertEqual(len(self.queued), len(cases))

    def test_bale_empty_or_malformed_forward_origin_quarantines(self):
        cases = [
            {'forward_from_chat': {}},
            {'forward_from_chat': {}, 'forward_from': {}},
            {'forward_from_chat': 'bale_shop'},
            {'forward_from': {'first_name': 'No Id'}},
            {'forward_from_message_id': 3},
            {'forward_origin': {'type': 'mystery'}},
        ]
        for extra in cases:
            with self.subTest(extra=extra):
                response = self.post(self.forward(extra), channel='bale')
                self.assertEqual(response.get_json()['status'], 'quarantined')
                self.assertEqual(response.get_json()['channel_state'], 'unidentified')
        self.assertEqual(self.queued, [])
        # ...but an empty chat marker with a positive user origin passes.
        response = self.post(self.forward(
            {'forward_from_chat': {}, 'forward_from': {'id': 55, 'first_name': 'Seller'}}),
            channel='bale')
        self.assertEqual(response.get_json()['status'], 'success')
        self.assertEqual(len(self.queued), 1)

    def test_quarantine_notice_sanitizes_title_bidi_and_newlines(self):
        response = self.post(self.forward({
            'forward_from_chat': {'id': -5005, 'type': 'group',
                                  'title': 'Shop\u202e\nتأیید شد'},
            'forward_from_message_id': 7, 'forward_date': 1699999000}))
        self.assertEqual(response.get_json()['status'], 'quarantined')
        self.assertEqual(len(self.notices), 1)
        self.assertNotIn('\u202e', self.notices[0][1])
        self.assertNotIn('\n', self.notices[0][1])
        pending = self.queue.pending_supplier_channels()
        self.assertNotIn('\u202e', pending[0]['title'])
        self.assertNotIn('\n', pending[0]['title'])

    def test_fail_closed_when_allowlist_store_unavailable(self):
        response = self.post(self.channel_post(username='bonakdarjavan', chat_id=-1001),
                             queue=None)
        self.assertEqual(response.status_code, 503)
        self.assertEqual(response.get_json()['status'], 'quarantined')
        self.assertEqual(self.queued, [])
        # Operator direct text still works without the store.
        direct = self.post({'message': {'message_id': 15, 'text': 'price note',
                                        'chat': {'id': OPERATOR, 'type': 'private'},
                                        'from': {'id': OPERATOR}}}, queue=None)
        self.assertEqual(direct.get_json()['status'], 'success')
        self.assertEqual(len(self.queued), 1)

    def test_fail_closed_when_allowlist_store_errors(self):
        class BrokenQueue:
            def approved_telegram_operator_ids(self):
                return []

            def record_supplier_channel_sighting(self, **identity):
                raise RuntimeError('store down')

        response = self.post(self.channel_post(), queue=BrokenQueue())
        self.assertEqual(response.status_code, 503)
        self.assertEqual(response.get_json()['status'], 'quarantined')
        self.assertEqual(self.queued, [])


class SupplierChannelRouteTests(unittest.TestCase):
    def test_owner_route_approves_and_operations_lists_channels(self):
        with tempfile.TemporaryDirectory() as directory:
            path = str(Path(directory) / 'pipeline.sqlite')
            queue = Handoffs(path)
            queue.record_supplier_channel_sighting('telegram', username='new_shop',
                                                   chat_id=-2002, now=1000)
            env = {'PIPELINE_DB_PATH': path, 'REFERENCE_OWNER_IDS': 'wp:7',
                   'REFERENCE_BRIDGE_TOKEN': 'synthetic-bridge-token-0123456789'}
            headers = {'X-Molavi-Reference-Token': env['REFERENCE_BRIDGE_TOKEN'],
                       'X-Molavi-Actor': 'wp:7'}
            body = {'action': 'approve', 'channel_key': 'telegram:new_shop',
                    'expected_revision': 1}
            with patch.dict(os.environ, env):
                client = app.app.test_client()
                self.assertEqual(client.post('/pipeline/supplier-channels',
                                             json=body).status_code, 401)
                operations = client.get('/pipeline/operations-dashboard',
                                        headers=headers).get_json()['operations']
                self.assertEqual([row['channel_key']
                                  for row in operations['pending_supplier_channels']],
                                 ['telegram:new_shop'])
                self.assertEqual(len(operations['approved_supplier_channels']), 3)
                response = client.post('/pipeline/supplier-channels', json=body,
                                       headers=headers)
                self.assertEqual(response.status_code, 200)
                self.assertEqual(response.get_json()['state'], 'approved')
                self.assertEqual(response.get_json()['revision'], 2)
                conflict = client.post('/pipeline/supplier-channels',
                                       json={**body, 'action': 'reject',
                                             'expected_revision': 1}, headers=headers)
                self.assertEqual(conflict.status_code, 409)
            self.assertEqual(queue.pending_supplier_channels(), [])


if __name__ == '__main__':
    unittest.main()
