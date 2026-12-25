import pathlib, shutil, subprocess, unittest

ROOT = pathlib.Path(__file__).resolve().parents[1]
PLUGIN = (ROOT / "wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
CORE_PATH = ROOT / "wp-content/plugins/example-hello-v2/src/OrderBooking.php"
CORE = CORE_PATH.read_text() if CORE_PATH.exists() else ""
LEDGER = (ROOT / "wp-content/plugins/example-hello-v2/src/DoubleEntryLedger.php").read_text()
SMOKE = (ROOT / "scripts/staging_smoke.mjs").read_text()
STORY = (ROOT / "stories/STORY-157-order-booking.md").read_text()
PHP = shutil.which("php") or str(pathlib.Path.home() / "workspace/tools/bin/php")


def php(code):
    return subprocess.run([PHP, "-r", code], capture_output=True, text=True, cwd=ROOT)


class T(unittest.TestCase):
    def test_pure_fixtures_bad_amounts_quantities_and_matrix(self):
        code = (
            "require 'wp-content/plugins/example-hello-v2/src/OrderBooking.php';"
            "use ChillyLean\\OrderBooking as B;"
            "$v = static fn($qty, $amt) => B::validateRequest('reserve', 7, 42, $qty, $amt, 'USD', 'fixture-key-1', 0);"
            "echo $v(2, 3000)->isOk() ? 'ok;' : 'bad;';"
            "foreach ([100.0, 10.5, '100', true, false, 0, -5, null] as $bad) {"
            "  $r = $v(1, $bad); echo (!$r->isOk() && 'invalid amount' === $r->error()) ? 'inv;' : 'bad;'; }"
            "$r = $v(1, B::MAX_CENTS + 1); echo (!$r->isOk() && 'amount overflow' === $r->error()) ? 'ovf;' : 'bad;';"
            "echo $v(1, B::MAX_CENTS)->isOk() ? 'max;' : 'bad;';"
            "foreach ([1.0, 1.5, '2', true, false, 0, -1, null] as $bad) {"
            "  echo !$v($bad, 100)->isOk() ? 'qinv;' : 'bad;'; }"
            "$r = $v(B::MAX_QUANTITY + 1, 100); echo (!$r->isOk() && 'quantity overflow' === $r->error()) ? 'qovf;' : 'bad;';"
            "echo $v(B::MAX_QUANTITY, 100)->isOk() ? 'qmax;' : 'bad;';"
            # Operation shapes: stock, capture and release fields.
            "echo B::validateRequest('stock', 0, 42, 3, 0, 'USD', 'fixture-key-1', 0)->isOk() ? 'stock;' : 'bad;';"
            "echo !B::validateRequest('stock', 7, 42, 3, 0, 'USD', 'fixture-key-1', 0)->isOk() ? 'stockwallet;' : 'bad;';"
            "echo !B::validateRequest('stock', 0, 42, 3, 100, 'USD', 'fixture-key-1', 0)->isOk() ? 'stockamt;' : 'bad;';"
            "echo B::validateRequest('capture', 7, 0, 0, 0, 'USD', 'fixture-key-1', 9)->isOk() ? 'cap;' : 'bad;';"
            "echo !B::validateRequest('capture', 7, 0, 0, 100, 'USD', 'fixture-key-1', 9)->isOk() ? 'capamt;' : 'bad;';"
            "echo !B::validateRequest('release', 7, 42, 0, 0, 'USD', 'fixture-key-1', 9)->isOk() ? 'relprod;' : 'bad;';"
            "echo !B::validateRequest('capture', 7, 0, 0, 0, 'USD', 'fixture-key-1', 0)->isOk() ? 'capnobooking;' : 'bad;';"
            "echo !B::validateRequest('reserve', 7, 42, 1, 100, 'EUR', 'fixture-key-1', 0)->isOk() ? 'cur;' : 'bad;';"
            "echo !B::validateRequest('reserve', 7, 42, 1, 100, 'USD', 'short', 0)->isOk() ? 'key;' : 'bad;';"
            "echo !B::validateRequest('provision', 7, 42, 1, 100, 'USD', 'fixture-key-1', 0)->isOk() ? 'op;' : 'bad;';"
            "echo !B::validateRequest('reserve', '7', 42, 1, 100, 'USD', 'fixture-key-1', 0)->isOk() ? 'uid;' : 'bad;';"
            # Authorisation matrix: admin stock, owner book, others no.
            "echo B::authorize(1, ['administrator'], true, 'stock', 0) ? 'admstock;' : 'bad;';"
            "echo !B::authorize(7, ['chilly_reseller'], false, 'stock', 0) ? 'nostock;' : 'bad;';"
            "echo B::authorize(7, ['chilly_reseller'], false, 'reserve', 7) ? 'own;' : 'bad;';"
            "echo B::authorize(7, ['customer'], false, 'capture', 7) ? 'owncap;' : 'bad;';"
            "echo B::authorize(1, ['administrator'], true, 'release', 7) ? 'admrel;' : 'bad;';"
            "echo !B::authorize(8, ['chilly_reseller'], false, 'reserve', 7) ? 'other;' : 'bad;';"
            "echo !B::authorize(8, ['customer'], false, 'capture', 7) ? 'othercap;' : 'bad;';"
            "echo !B::authorize(0, [], false, 'reserve', 7) ? 'anon;' : 'bad;';"
            "echo !B::authorize(1, ['administrator'], 'yes', 'stock', 0) ? 'captype;' : 'bad;';"
            "echo !B::authorize(7, 'chilly_reseller', false, 'reserve', 7) ? 'roletype;' : 'bad;';"
            # Balanced legs and deltas per operation.
            "foreach (['reserve','capture','release'] as $op) {"
            "  $legs = B::legs($op, 7, 500); $sum = 0;"
            "  foreach ($legs as $leg) { $sum += $leg['cents']; }"
            "  echo (2 === count($legs) && 0 === $sum) ? $op . ';' : 'bad;'; }"
            "echo ([] === B::legs('stock', 7, 500)) ? 'stocklegs;' : 'bad;';"
            "echo (-500 === B::availableDelta('reserve', 500) && 0 === B::availableDelta('capture', 500)"
            "  && 500 === B::availableDelta('release', 500)) ? 'delta;' : 'bad;';"
            "echo ('hold' === B::journalKind('reserve') && 'capture' === B::journalKind('capture')"
            "  && 'release' === B::journalKind('release') && '' === B::journalKind('stock')) ? 'kinds;' : 'bad;';"
            # State machine: reserved only, terminal states closed.
            "echo B::transitionAllowed('reserved', 'capture') ? 'tcap;' : 'bad;';"
            "echo B::transitionAllowed('reserved', 'release') ? 'trel;' : 'bad;';"
            "foreach (['captured','released','failed',''] as $from) {"
            "  echo (!B::transitionAllowed($from, 'capture') && !B::transitionAllowed($from, 'release')) ? 'term;' : 'bad;'; }"
            "echo !B::transitionAllowed('reserved', 'reserve') ? 'tres;' : 'bad;';"
            # Inventory guards: oversell, corrupt, overflow.
            "echo B::inventoryAllows('reserve', 2, 0, 2)->isOk() ? 'exact;' : 'bad;';"
            "$r = B::inventoryAllows('reserve', 1, 0, 2); echo (!$r->isOk() && 'oversell' === $r->error()) ? 'over;' : 'bad;';"
            "echo B::inventoryAllows('capture', 0, 2, 2)->isOk() ? 'capok;' : 'bad;';"
            "echo !B::inventoryAllows('capture', 5, 1, 2)->isOk() ? 'capcorrupt;' : 'bad;';"
            "echo !B::inventoryAllows('release', 5, 1, 2)->isOk() ? 'relcorrupt;' : 'bad;';"
            "$r = B::inventoryAllows('stock', B::MAX_INVENTORY, 0, 1); echo (!$r->isOk() && 'overflow' === $r->error()) ? 'stockovf;' : 'bad;';"
            "echo !B::inventoryAllows('reserve', -1, 0, 1)->isOk() ? 'neg;' : 'bad;';"
            # Payload hash: any field change changes identity.
            "$base = B::validateRequest('reserve', 7, 42, 2, 3000, 'USD', 'fixture-key-1', 0)->value();"
            "$h = B::payloadHash($base);"
            "foreach (['amount_cents' => 3001, 'quantity' => 3, 'product_id' => 43,"
            "  'wallet_user_id' => 8, 'operation' => 'stock', 'booking_id' => 9] as $k => $val) {"
            "  $alt = $base; $alt[$k] = $val; echo B::payloadHash($alt) !== $h ? 'hash;' : 'bad;'; }"
        )
        r = php(code)
        self.assertEqual(
            r.stdout,
            "ok;" + "inv;" * 8 + "ovf;max;" + "qinv;" * 8 + "qovf;qmax;"
            "stock;stockwallet;stockamt;cap;capamt;relprod;capnobooking;cur;key;op;uid;"
            "admstock;nostock;own;owncap;admrel;other;othercap;anon;captype;roletype;"
            "reserve;capture;release;stocklegs;delta;kinds;tcap;trel;"
            + "term;" * 4
            + "tres;exact;over;capok;capcorrupt;relcorrupt;stockovf;neg;"
            + "hash;" * 6,
            r.stderr,
        )

    def test_schema_inventory_bookings_claims_audit_unique(self):
        for s in ["SCHEMA_VERSION = 1", "MAX_QUANTITY = 1000000",
                  "chilly_booking_inventory", "chilly_booking_orders",
                  "chilly_booking_claims", "chilly_booking_audit",
                  "available_quantity BIGINT NOT NULL",
                  "reserved_quantity BIGINT NOT NULL",
                  "sold_quantity BIGINT NOT NULL",
                  "UNIQUE KEY idempotency_key (idempotency_key)",
                  "PRIMARY KEY (idempotency_key)",
                  "amount_cents BIGINT NOT NULL", "state VARCHAR(16) NOT NULL",
                  "chilly_booking_schema_version", "dbDelta"]:
            self.assertIn(s, PLUGIN + CORE)
        self.assertNotRegex(CORE, r"(?i)\b(FLOAT|DOUBLE|DECIMAL)\s*\(")
        # Journal kind extended for capture settlement.
        self.assertIn("'capture'", LEDGER)

    def test_atomic_lock_order_conditional_and_idempotency(self):
        apply = PLUGIN.split("function chilly_order_booking_apply(")[1].split(
            "function chilly_order_booking_apply_current_user")[0]
        self.assertIn("chilly_catalogue_host_ok()", apply)
        self.assertIn("START TRANSACTION", apply)
        # Wallet locked before claim check, inventory, booking, hold.
        self.assertLess(apply.index("FROM $wallets WHERE user_id = %d FOR UPDATE"),
                        apply.index("FROM $claims WHERE idempotency_key = %s"))
        self.assertLess(apply.index("FROM $claims WHERE idempotency_key = %s"),
                        apply.index("FROM $inventory WHERE product_id = %d FOR UPDATE"))
        self.assertLess(apply.index("FROM $inventory WHERE product_id = %d FOR UPDATE"),
                        apply.index("FROM $bookings WHERE id = %d FOR UPDATE"))
        self.assertLess(apply.index("FROM $bookings WHERE id = %d FOR UPDATE"),
                        apply.index("FROM $holds WHERE id = %d FOR UPDATE"))
        # Conditional guards re-check money and stock in the UPDATE.
        for s in ["balance_cents >= %d", "balance_cents <= %d",
                  "available_quantity >= %d", "reserved_quantity >= %d",
                  "available_quantity <= %d",
                  "INSERT IGNORE INTO $journals",
                  "INSERT IGNORE INTO $claims", "hash_equals",
                  "chilly_order_booking_duplicate", "'mismatch'",
                  "'insufficient'", "'oversell'", "ROLLBACK", "COMMIT"]:
            self.assertIn(s, apply)
        # Terminal states move once, conditionally.
        self.assertIn("state = 'captured', capture_journal_id", apply)
        self.assertIn("state = 'released', release_journal_id", apply)
        self.assertIn("AND state = 'reserved'", apply)
        # Booking holds are state booked, so the Story 156 wallet
        # release path (state held only) cannot bypass a booking.
        self.assertIn("AND state = 'booked'", apply)
        self.assertIn("'USD', 'booked'", apply)
        self.assertIn("transitionAllowed", apply)

    def test_audit_and_mirror_in_same_transaction(self):
        apply = PLUGIN.split("function chilly_order_booking_apply(")[1].split(
            "function chilly_order_booking_apply_current_user")[0]
        tail = apply.split("INSERT IGNORE INTO $journals")[1]
        for s in ["INSERT INTO $legs_table", "'booking_' . $operation",
                  "chilly_order_booking_audit"]:
            self.assertIn(s, tail.split("COMMIT")[0])
        # Audit is append-only: no update or delete path.
        self.assertNotRegex(PLUGIN, r"(?i)(UPDATE|DELETE FROM)\s+\$audit_table[^;]*booking")
        self.assertNotRegex(PLUGIN, r"(?i)(UPDATE|DELETE FROM)[^;]*chilly_booking_audit")

    def test_boundary_actor_from_current_user_no_public_trigger(self):
        boundary = PLUGIN.split(
            "function chilly_order_booking_apply_current_user")[1].split(
            "function chilly_order_booking_proof")[0]
        self.assertIn("wp_get_current_user()", boundary)
        self.assertIn("current_user_can( 'manage_options' )", boundary)
        self.assertNotIn("register_rest_route", PLUGIN)
        self.assertNotIn("wp_ajax_nopriv", PLUGIN)
        self.assertNotIn("admin_post_chilly_booking", PLUGIN)
        # No supplier or payment-rail call in the new core.
        self.assertNotRegex(CORE, r"(?i)supplier_|payram|wp_remote|curl_")

    def test_proof_fixtures_and_smoke(self):
        for s in ["story157-proof-stock", "story157-proof-reserve",
                  "story157-proof-oversell", "story157-proof-insufficient",
                  "story157-proof-capture", "story157-proof-release",
                  "story157-proof-capture-again",
                  "story157-proof-release-captured",
                  "story157-proof-release-again",
                  "story157-proof-capture-released",
                  "story157-proof-float", "10.5", "'100'", "true",
                  "story157-proof-overflow-amount",
                  "story157-proof-overflow-quantity",
                  "innodb_lock_wait_timeout = 2", "story157-proof-race",
                  "'transitions'  => $transitions",
                  "data-order-booking-proof"]:
            self.assertIn(s, PLUGIN)
        for s in ["data-order-booking-proof", "orderBookingProof",
                  'booking.applied !== "5"', 'booking.duplicate !== "4"',
                  'booking.transitions !== "4"', 'booking.oversell !== "1"',
                  'booking.balance !== "7000"', 'booking.available !== "1"',
                  'booking.sold !== "2"', 'booking.race !== "1"']:
            self.assertIn(s, SMOKE + PLUGIN)

    def test_story_contract(self):
        for s in ["Story 157", "dry-run test2 only", "live",
                  "Ask Check Decide Save Pick", "cannot oversell",
                  "No real payment", "2026-12-25 08:59 Asia/Dubai"]:
            self.assertIn(s, STORY)


if __name__ == "__main__":
    unittest.main()
