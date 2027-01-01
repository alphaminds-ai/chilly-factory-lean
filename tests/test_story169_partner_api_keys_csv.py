import pathlib, re, shutil, subprocess, unittest

ROOT = pathlib.Path(__file__).resolve().parents[1]
PLUGIN = (ROOT / "wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
CORE_PATH = ROOT / "wp-content/plugins/example-hello-v2/src/PartnerApiKeys.php"
CORE = CORE_PATH.read_text() if CORE_PATH.exists() else ""
SMOKE = (ROOT / "scripts/staging_smoke.mjs").read_text()
STORY = (ROOT / "stories/STORY-169-partner-api-keys-csv.md").read_text() \
    if (ROOT / "stories/STORY-169-partner-api-keys-csv.md").exists() else ""
PHP = shutil.which("php") or str(pathlib.Path.home() / "workspace/tools/bin/php")
REQ = "require 'wp-content/plugins/example-hello-v2/src/PartnerApiKeys.php';use ChillyLean\\PartnerApiKeys as T;"


def php(code):
    return subprocess.run([PHP, "-r", REQ + code], capture_output=True, text=True, cwd=ROOT)


class T(unittest.TestCase):
    def test_authorize_matrix(self):
        code = (
            # Create: only the partner owner themself in the
            # chilly_reseller role. An administrator creating
            # for someone else, a customer, another partner and
            # every malformed actor are forbidden.
            "echo T::authorizeCreate(7, ['chilly_reseller'], false, 7) ? 'own;' : 'bad;';"
            "echo !T::authorizeCreate(9, ['administrator'], true, 7) ? 'admcreate;' : 'bad;';"
            "echo !T::authorizeCreate(7, ['customer'], false, 7) ? 'cust;' : 'bad;';"
            "echo !T::authorizeCreate(8, ['chilly_reseller'], false, 7) ? 'other;' : 'bad;';"
            "echo !T::authorizeCreate(0, [], false, 7) ? 'anon;' : 'bad;';"
            "echo !T::authorizeCreate('7', ['chilly_reseller'], false, 7) ? 'strid;' : 'bad;';"
            "echo !T::authorizeCreate(7, 'chilly_reseller', false, 7) ? 'strroles;' : 'bad;';"
            "echo !T::authorizeCreate(7, [7], false, 7) ? 'introle;' : 'bad;';"
            "echo !T::authorizeCreate(null, null, null, null) ? 'nulls;' : 'bad;';"
            # List: the partner owner, or an administrator with
            # manage_options exactly true viewing a named owner.
            "echo T::authorizeList(7, ['chilly_reseller'], false, 7) ? 'listown;' : 'bad;';"
            "echo T::authorizeList(9, ['administrator'], true, 7) ? 'listadm;' : 'bad;';"
            "echo !T::authorizeList(9, ['administrator'], false, 7) ? 'listnocap;' : 'bad;';"
            "echo !T::authorizeList(9, ['administrator'], 'yes', 7) ? 'listcaptype;' : 'bad;';"
            "echo !T::authorizeList(8, ['chilly_reseller'], false, 7) ? 'listother;' : 'bad;';"
            "echo !T::authorizeList(7, ['customer'], false, 7) ? 'listcust;' : 'bad;';"
            # Revoke and verify: the partner owner only, never
            # an administrator (metadata-only in this story).
            "echo T::authorizeRevoke(7, ['chilly_reseller'], false, 7) ? 'revown;' : 'bad;';"
            "echo !T::authorizeRevoke(9, ['administrator'], true, 7) ? 'revadm;' : 'bad;';"
            "echo T::authorizeVerify(7, ['chilly_reseller'], false, 7) ? 'verown;' : 'bad;';"
            "echo !T::authorizeVerify(9, ['administrator'], true, 7) ? 'veradm;' : 'bad;';"
            "echo !T::authorizeVerify(8, ['chilly_reseller'], false, 7) ? 'verother;' : 'bad;';"
            # CSV: the partner owner only.
            "echo T::authorizeCsv(7, ['chilly_reseller'], false, 7) ? 'csvown;' : 'bad;';"
            "echo !T::authorizeCsv(9, ['administrator'], true, 7) ? 'csvadm;' : 'bad;';"
            "echo !T::authorizeCsv(8, ['chilly_reseller'], false, 7) ? 'csvother;' : 'bad;';"
        )
        r = php(code)
        self.assertEqual(
            r.stdout,
            "own;admcreate;cust;other;anon;strid;strroles;introle;nulls;"
            "listown;listadm;listnocap;listcaptype;listother;listcust;"
            "revown;revadm;verown;veradm;verother;"
            "csvown;csvadm;csvother;",
            r.stderr,
        )

    def test_validate_create(self):
        code = (
            "$v = T::validateCreate(7, 'Main store key', 'partner-key-1');"
            "echo $v->isOk() && 7 === $v->value()['owner_user_id'] && 'Main store key' === $v->value()['label'] ? 'ok;' : 'bad;';"
            # Labels are trimmed before storage and hashing.
            "$t = T::validateCreate(7, '  Padded  ', 'partner-key-1');"
            "echo $t->isOk() && 'Padded' === $t->value()['label'] ? 'trim;' : 'bad;';"
            "echo T::validateCreate(7, str_repeat('a', T::LABEL_MAX), 'partner-key-1')->isOk() ? 'labelcap;' : 'bad;';"
            # Owner: zero, negative, string and float never pass.
            "foreach ([0, -1, '7', 7.0, null] as $bad_owner) {"
            "  echo !T::validateCreate($bad_owner, 'Label', 'partner-key-1')->isOk() ? 'owner;' : 'bad;'; }"
            # Label: empty, whitespace, over cap, control
            # characters and non-strings never pass.
            "foreach (['', '   ', str_repeat('a', T::LABEL_MAX + 1), \"a\\x01b\", 42, null] as $bad_label) {"
            "  echo !T::validateCreate(7, $bad_label, 'partner-key-1')->isOk() ? 'label;' : 'bad;'; }"
            # Key: the wallet service key shape.
            "foreach (['short', 'bad key!', '-leading-dash', '', null, 12345678] as $bad_key) {"
            "  echo !T::validateCreate(7, 'Label', $bad_key)->isOk() ? 'key;' : 'bad;'; }"
            "echo T::validateCreate(7, 'Label', 'a2345678')->isOk() ? 'keyok;' : 'bad;';"
        )
        r = php(code)
        self.assertEqual(
            r.stdout,
            "ok;trim;labelcap;" + "owner;" * 5 + "label;" * 6 + "key;" * 6 + "keyok;",
            r.stderr,
        )

    def test_secret_shape_hash_and_payload(self):
        code = (
            "$sample = 'chk_0123abcd' . str_repeat('ef', 24);"
            "echo 60 === T::SECRET_LENGTH && T::SECRET_LENGTH === strlen($sample) ? 'len;' : 'bad;';"
            "$p = T::parseSecret($sample);"
            "echo $p->isOk() && 'chk_0123abcd' === $p->value()['prefix'] ? 'prefix;' : 'bad;';"
            "echo $p->value()['hash'] === hash('sha256', $sample) ? 'hash;' : 'bad;';"
            "echo T::secretHash($sample) === hash('sha256', $sample) ? 'sechash;' : 'bad;';"
            "echo T::prefixOf($sample) === 'chk_0123abcd' ? 'prefixof;' : 'bad;';"
            # Malformed secrets never parse: wrong marker,
            # uppercase hex, short, long and non-strings.
            "foreach (['xxx_0123abcd' . str_repeat('ef', 24), 'chk_0123ABCD' . str_repeat('ef', 24),"
            "  'chk_0123abcd' . str_repeat('ef', 23), 'chk_0123abcd' . str_repeat('ef', 25),"
            "  '', null, 42] as $bad_secret) {"
            "  echo !T::parseSecret($bad_secret)->isOk() ? 'badsecret;' : 'bad;'; }"
            # Payload hash is stable and binds owner and label.
            "$h = T::payloadHash(7, 'Main');"
            "echo $h === T::payloadHash(7, 'Main') ? 'stable;' : 'bad;';"
            "echo $h === hash('sha256', 'partnerkey|7|Main') ? 'formula;' : 'bad;';"
            "echo $h !== T::payloadHash(8, 'Main') ? 'diffowner;' : 'bad;';"
            "echo $h !== T::payloadHash(7, 'Other') ? 'difflabel;' : 'bad;';"
        )
        r = php(code)
        self.assertEqual(
            r.stdout,
            "len;prefix;hash;sechash;prefixof;" + "badsecret;" * 7
            + "stable;formula;diffowner;difflabel;",
            r.stderr,
        )

    def test_key_view_allowlist(self):
        code = (
            "$row = ['id' => 5, 'owner_user_id' => 7, 'label' => 'Main',"
            "  'prefix' => 'chk_0123abcd', 'state' => 'active',"
            "  'created_at' => '2026-12-31 01:00:00', 'revoked_at' => '',"
            "  'last_used_at' => '2026-12-31 02:00:00',"
            "  'secret_hash' => 'syn-p1', 'secret' => 'syn-p2', 'payload_hash' => 'syn-p3',"
            "  'wholesaleCost' => 111, 'email' => 'leak@example.com'];"
            "$view = T::keyView($row);"
            "echo (['id','owner_user_id','label','prefix','state','created_at','revoked_at','last_used_at']"
            "  === array_keys($view)) ? 'keys;' : 'bad;';"
            "$json = json_encode($view);"
            "foreach (['syn-p1', 'syn-p2', 'syn-p3', 'secret_hash', 'payload_hash', 'wholesaleCost',"
            "  'email', 'leak@example.com'] as $needle) {"
            "  echo false === strpos($json, $needle) ? 'redacted;' : 'bad;'; }"
            "echo 5 === $view['id'] && 7 === $view['owner_user_id'] && 'Main' === $view['label']"
            "  && 'chk_0123abcd' === $view['prefix'] && 'active' === $view['state'] ? 'vals;' : 'bad;';"
            "foreach (['active', 'revoked'] as $state) {"
            "  echo $state === T::keyView(['state' => $state])['state'] ? 'state;' : 'bad;'; }"
            "echo '' === T::keyView(['state' => 'syn-p4'])['state'] ? 'unknown;' : 'bad;';"
            # Poisoned scalars, prefixes and timestamps fail closed.
            "$poison = T::keyView(['id' => '5', 'owner_user_id' => -1, 'prefix' => 'chk_0123abcg',"
            "  'label' => str_repeat('a', T::LABEL_MAX + 1), 'created_at' => 'yesterday', 'revoked_at' => 123]);"
            "echo 0 === $poison['id'] && 0 === $poison['owner_user_id'] && '' === $poison['prefix']"
            "  && '' === $poison['label'] && '' === $poison['created_at'] && '' === $poison['revoked_at'] ? 'poison;' : 'bad;';"
        )
        r = php(code)
        self.assertEqual(
            r.stdout,
            "keys;" + "redacted;" * 8 + "vals;" + "state;" * 2 + "unknown;poison;",
            r.stderr,
        )

    def test_csv_rows_pricing_and_fingerprint(self):
        code = (
            "$rows = ["
            "  ['product_id' => 501, 'destination' => 'Japan', 'plan' => 'Japan 5GB', 'base_cents' => 1000, 'currency' => 'USD'],"
            "  ['product_id' => 502, 'destination' => 'France', 'plan' => 'France 10GB', 'base_cents' => 2000, 'currency' => 'USD'],"
            "];"
            "$preview = T::buildPreview($rows, 10);"
            "echo $preview->isOk() && 2 === $preview->value()['row_count'] ? 'count;' : 'bad;';"
            # Prices come from ResellerStore::priceCents:
            # 1000 at markup 10 rounds up to 1100, 2000 to 2200.
            "echo 1100 === $preview->value()['rows'][0]['price_cents']"
            "  && 2200 === $preview->value()['rows'][1]['price_cents'] ? 'priced;' : 'bad;';"
            "echo (['product_id','destination','plan','price_cents','currency']"
            "  === array_keys($preview->value()['rows'][0])) ? 'rowkeys;' : 'bad;';"
            "$fp = $preview->value()['fingerprint'];"
            "echo 64 === strlen($fp) && $fp === T::buildPreview($rows, 10)->value()['fingerprint'] ? 'fpstable;' : 'bad;';"
            "echo $fp !== T::buildPreview($rows, 20)->value()['fingerprint'] ? 'fpmarkup;' : 'bad;';"
            "$changed = $rows; $changed[0]['plan'] = 'Japan 10GB';"
            "echo $fp !== T::buildPreview($changed, 10)->value()['fingerprint'] ? 'fprow;' : 'bad;';"
            # Invalid rows and markups never build a preview.
            "foreach ([0, -1, '501', 5.5, null] as $bad_id) {"
            "  $bad = $rows; $bad[0]['product_id'] = $bad_id;"
            "  echo !T::buildPreview($bad, 10)->isOk() ? 'product;' : 'bad;'; }"
            "foreach (['', '  '] as $bad_dest) {"
            "  $bad = $rows; $bad[0]['destination'] = $bad_dest;"
            "  echo !T::buildPreview($bad, 10)->isOk() ? 'dest;' : 'bad;'; }"
            "foreach ([-1, '1000', 10.5, null] as $bad_base) {"
            "  $bad = $rows; $bad[0]['base_cents'] = $bad_base;"
            "  echo !T::buildPreview($bad, 10)->isOk() ? 'base;' : 'bad;'; }"
            "foreach (['EUR', 'usd', ''] as $bad_currency) {"
            "  $bad = $rows; $bad[0]['currency'] = $bad_currency;"
            "  echo !T::buildPreview($bad, 10)->isOk() ? 'currency;' : 'bad;'; }"
            "foreach ([-1, 201, '10', 10.5, null] as $bad_markup) {"
            "  echo !T::buildPreview($rows, $bad_markup)->isOk() ? 'markup;' : 'bad;'; }"
            "echo !T::buildPreview(['not-a-row'], 10)->isOk() ? 'rowtype;' : 'bad;';"
            # A missing currency defaults to USD, like the
            # gathering layer supplies.
            "$nocurr = $rows; unset($nocurr[0]['currency']);"
            "echo T::buildPreview($nocurr, 10)->isOk() ? 'defcurr;' : 'bad;';"
        )
        r = php(code)
        self.assertEqual(
            r.stdout,
            "count;priced;rowkeys;fpstable;fpmarkup;fprow;"
            + "product;" * 5 + "dest;" * 2 + "base;" * 4
            + "currency;" * 3 + "markup;" * 5 + "rowtype;defcurr;",
            r.stderr,
        )

    def test_csv_build_escaping_and_formula_guard(self):
        code = (
            "$rows = ["
            "  ['product_id' => 501, 'destination' => 'Japan, East', 'plan' => 'Say \"Hi\" plan', 'base_cents' => 1000, 'currency' => 'USD'],"
            "  ['product_id' => 502, 'destination' => 'France', 'plan' => '=SUM(A1:A2)', 'base_cents' => 2000, 'currency' => 'USD'],"
            "  ['product_id' => 503, 'destination' => 'Spain', 'plan' => '+34600 promo', 'base_cents' => 500, 'currency' => 'USD'],"
            "  ['product_id' => 504, 'destination' => 'Italy', 'plan' => '-5GB deal', 'base_cents' => 500, 'currency' => 'USD'],"
            "  ['product_id' => 505, 'destination' => 'Malta', 'plan' => '@handle deal', 'base_cents' => 500, 'currency' => 'USD'],"
            "];"
            "$csv = T::buildCsv($rows, 0);"
            "echo $csv->isOk() ? 'ok;' : 'bad;';"
            "$text = $csv->value();"
            "echo str_starts_with($text, \"product_id,destination,plan,price_cents,currency\\n\") ? 'header;' : 'bad;';"
            "echo str_contains($text, '501,\"Japan, East\",\"Say \"\"Hi\"\" plan\",1000,USD') ? 'quoted;' : 'bad;';"
            "echo str_contains($text, \"502,France,'=SUM(A1:A2),2000,USD\") ? 'formulaeq;' : 'bad;';"
            "echo str_contains($text, \"503,Spain,'+34600 promo,500,USD\") ? 'formulaplus;' : 'bad;';"
            "echo str_contains($text, \"504,Italy,'-5GB deal,500,USD\") ? 'formulaminus;' : 'bad;';"
            "echo str_contains($text, \"505,Malta,'@handle deal,500,USD\") ? 'formulaat;' : 'bad;';"
            "echo !str_contains($text, 'base_cents') && !str_contains($text, 'supplier') ? 'allowlist;' : 'bad;';"
            "echo \"x\" === T::csvField('x') && '\"a,b\"' === T::csvField('a,b')"
            "  && \"'=x\" === T::csvField('=x') ? 'field;' : 'bad;';"
            "echo !T::buildCsv([['product_id' => 0]], 0)->isOk() ? 'badrows;' : 'bad;';"
        )
        r = php(code)
        self.assertEqual(
            r.stdout,
            "ok;header;quoted;formulaeq;formulaplus;formulaminus;formulaat;allowlist;field;badrows;",
            r.stderr,
        )

    def test_create_and_drop_sql_guards(self):
        code = (
            "$sql = T::createSql('wp_chilly_partner_keys', 'wp_chilly_partner_keys_audit', 'wp_chilly_partner_csv_consents', '');"
            "echo 3 === count($sql) ? 'three;' : 'bad;';"
            "echo [] === T::createSql('bad-name', 'wp_chilly_partner_keys_audit', 'wp_chilly_partner_csv_consents', '') ? 'badkeys;' : 'bad;';"
            "echo [] === T::createSql('wp_chilly_partner_keys', 'bad;name', 'wp_chilly_partner_csv_consents', '') ? 'badaudit;' : 'bad;';"
            "echo [] === T::createSql('wp_chilly_partner_keys', 'wp_chilly_partner_keys_audit', '', '') ? 'badconsent;' : 'bad;';"
            "$drop = T::dropSql('wp_chilly_partner_keys', 'wp_chilly_partner_keys_audit', 'wp_chilly_partner_csv_consents');"
            # Downgrade drops consent and audit before keys.
            "echo 'DROP TABLE IF EXISTS wp_chilly_partner_csv_consents' === $drop[0]"
            "  && 'DROP TABLE IF EXISTS wp_chilly_partner_keys_audit' === $drop[1]"
            "  && 'DROP TABLE IF EXISTS wp_chilly_partner_keys' === $drop[2] ? 'droporder;' : 'bad;';"
            "echo [] === T::dropSql('bad-name', 'wp_chilly_partner_keys_audit', 'wp_chilly_partner_csv_consents') ? 'dropbad;' : 'bad;';"
            "echo [] === T::dropSql('wp_chilly_partner_keys', 'wp_chilly_partner_keys_audit', '') ? 'dropempty;' : 'bad;';"
            "echo 1 === T::SCHEMA_VERSION ? 'schema;' : 'bad;';"
            "echo 'chilly_reseller' === T::PARTNER_ROLE ? 'role;' : 'bad;';"
        )
        r = php(code)
        self.assertEqual(
            r.stdout,
            "three;badkeys;badaudit;badconsent;droporder;dropbad;dropempty;schema;role;",
            r.stderr,
        )
        for s in ["owner_user_id", "label VARCHAR(64)", "prefix VARCHAR(12)",
                  "secret_hash CHAR(64)", "state VARCHAR(16) NOT NULL DEFAULT 'active'",
                  "idempotency_key VARCHAR(128) NOT NULL", "payload_hash CHAR(64)",
                  "revoked_at DATETIME", "last_used_at DATETIME",
                  "UNIQUE KEY idempotency_key (idempotency_key)",
                  "KEY prefix_lookup (prefix)", "KEY owner_state (owner_user_id, state)",
                  "operation VARCHAR(16) NOT NULL", "key_id BIGINT UNSIGNED",
                  "KEY owner_created (owner_user_id, id)",
                  "fingerprint CHAR(64)", "token_hash CHAR(64)",
                  "UNIQUE KEY token_hash (token_hash)",
                  "state VARCHAR(16) NOT NULL DEFAULT 'granted'", "used_at DATETIME"]:
            self.assertIn(s, CORE)
        # No column can hold a plaintext secret or a label
        # beyond the audited metadata shape.
        self.assertNotIn("secret VARCHAR", CORE)
        self.assertNotIn("secret TEXT", CORE)

    def test_wp_layer_functions_and_boundaries(self):
        for name in ["chilly_partner_keys_tables", "chilly_partner_keys_migrate",
                     "chilly_partner_keys_audit", "chilly_partner_keys_create",
                     "chilly_partner_keys_reveal", "chilly_partner_keys_list",
                     "chilly_partner_keys_revoke", "chilly_partner_keys_verify",
                     "chilly_partner_csv_preview", "chilly_partner_csv_download",
                     "chilly_partner_csv_catalogue",
                     "chilly_partner_keys_create_current_user",
                     "chilly_partner_keys_list_current_user",
                     "chilly_partner_keys_reveal_current_user",
                     "chilly_partner_keys_revoke_current_user",
                     "chilly_partner_keys_verify_current_user",
                     "chilly_partner_csv_preview_current_user",
                     "chilly_partner_csv_download_current_user",
                     "chilly_partner_keys_proof", "chilly_partner_keys_proof_run",
                     "chilly_partner_keys_marker"]:
            self.assertIn(f"function {name}(", PLUGIN)
        for s in ["chilly_partner_keys", "chilly_partner_keys_audit",
                  "chilly_partner_csv_consents", "chilly_partner_keys_schema_version",
                  "chilly_partner_keys_proof_v1",
                  "PartnerApiKeys::validateCreate(", "PartnerApiKeys::authorizeCreate(",
                  "PartnerApiKeys::authorizeList(", "PartnerApiKeys::authorizeRevoke(",
                  "PartnerApiKeys::authorizeVerify(", "PartnerApiKeys::authorizeCsv(",
                  "PartnerApiKeys::payloadHash(", "PartnerApiKeys::parseSecret(",
                  "PartnerApiKeys::buildPreview(", "PartnerApiKeys::buildCsv(",
                  "PartnerApiKeys::createSql(", "PartnerApiKeys::dropSql(",
                  "data-partner-keys-proof", "999070", "999071", "999072", "999073"]:
            self.assertIn(s, PLUGIN)
        # The secret is generated with random_bytes in the
        # WP layer and hashed before storage; markup comes
        # from ResellerStore through the core, and the
        # catalogue gathering reuses chilly_store_catalogue
        # plus the Story 147 markup user meta.
        create = PLUGIN.split("function chilly_partner_keys_create(")[1].split(
            "function chilly_partner_keys_reveal(")[0]
        self.assertIn("random_bytes( 4 )", create)
        self.assertIn("random_bytes( 24 )", create)
        self.assertIn("PartnerApiKeys::secretHash( $secret )", create)
        self.assertIn("hash_equals( (string) $existing->payload_hash, $hash )", create)
        verify = PLUGIN.split("function chilly_partner_keys_verify(")[1].split(
            "function chilly_partner_csv_preview(")[0]
        self.assertIn("hash_equals( (string) $row->secret_hash", verify)
        self.assertIn("last_used_at", verify)
        catalogue = PLUGIN.split("function chilly_partner_csv_catalogue(")[1].split(
            "function chilly_partner_keys_create_current_user(")[0]
        self.assertIn("chilly_store_catalogue( 100 )", catalogue)
        self.assertIn("get_user_meta( $owner_id, 'chilly_markup_percent', true )", catalogue)
        # The core prices through ResellerStore, never a
        # local copy of the markup math.
        self.assertIn("ResellerStore::priceCents(", CORE)
        self.assertIn("ResellerStore::markupOk(", CORE)
        self.assertNotIn("100 + $markup", CORE)
        # Current-user wrappers take the actor from WordPress.
        wrappers = PLUGIN.split("function chilly_partner_keys_create_current_user(")[1].split(
            "function chilly_partner_keys_proof(")[0]
        self.assertEqual(wrappers.count("wp_get_current_user()"), 7)
        self.assertEqual(wrappers.count("current_user_can( 'manage_options' )"), 7)

    def test_no_public_surface_for_partner_keys(self):
        layer = PLUGIN.split("function chilly_partner_keys_tables(")[1].split(
            "function chilly_partner_keys_marker(")[0]
        self.assertNotIn("register_rest_route", layer)
        self.assertNotIn("wp_ajax", layer)
        self.assertNotIn("admin_post_", layer)
        self.assertNotIn("<form", layer)
        self.assertNotIn("<button", layer)
        self.assertNotIn("wp_remote", layer)

    def test_proof_is_failure_safe_and_retryable(self):
        wrapper = PLUGIN.split("function chilly_partner_keys_proof(")[1].split(
            "function chilly_partner_keys_proof_run(")[0]
        self.assertIn("catch ( \\Throwable $error )", wrapper)
        self.assertIn("chilly_partner_keys_proof_run()", wrapper)
        self.assertIn("$recorded['complete'] ?? 0", wrapper)
        self.assertIn("'complete'         => 0", wrapper)
        self.assertIn("'diagnostics'", wrapper)
        self.assertIn("$error->getMessage()", wrapper)
        body = PLUGIN.split("function chilly_partner_keys_proof_run(")[1].split(
            "add_action( 'plugins_loaded', 'chilly_partner_keys_proof'")[0]
        self.assertIn("'complete'         => 1", body)
        self.assertIn("$record['complete']    = 0", body)
        self.assertIn("'check failed: '", body)
        self.assertIn("$failed_checks", body)
        for s in ["story169-proof-key-1", "story169-proof-invalid-1",
                  "story169-proof-forbidden-", "25 === $audit_delta",
                  "999070", "999071", "999072", "999073"]:
            self.assertIn(s, body)

    def test_proof_fixtures_and_smoke(self):
        for s in ["data-partner-keys-proof", "partnerKeys",
                  'partnerKeys.complete !== "1"', 'partnerKeys.created !== "1"',
                  'partnerKeys.secretOnce !== "1"', 'partnerKeys.duplicate !== "1"',
                  'partnerKeys.mismatch !== "1"', 'partnerKeys.invalid !== "1"',
                  'partnerKeys.forbidden !== "9"', 'partnerKeys.reveal !== "1"',
                  'partnerKeys.list !== "1"', 'partnerKeys.verify !== "1"',
                  'partnerKeys.revoked !== "1"', 'partnerKeys.csvRows !== "2"',
                  'partnerKeys.preview !== "1"', 'partnerKeys.consentRequired !== "1"',
                  'partnerKeys.download !== "1"', 'partnerKeys.replay !== "1"',
                  'partnerKeys.fingerprint !== "1"', 'partnerKeys.redacted !== "1"',
                  'partnerKeys.audit !== "25"', 'partnerKeys.migration !== "1"',
                  'partnerKeys.downgrade !== "1"', 'partnerKeys.schema !== "1"',
                  'partnerKeys.dryRun !== "1"']:
            self.assertIn(s, SMOKE + PLUGIN)

    def test_wp_layer_proof_and_direct_sequence_execute_under_stubs(self):
        harness = ROOT / "tests/run-story169-wp-layer.php"
        self.assertTrue(harness.exists())
        harness_text = harness.read_text()
        for s in ["chilly_topup_proof_v1", "story169 wp-layer"]:
            self.assertIn(s, harness_text)
        r = subprocess.run([PHP, str(harness)], capture_output=True, text=True, cwd=ROOT)
        self.assertEqual(r.returncode, 0, (r.stdout + r.stderr)[-3000:])
        self.assertIn("story169 wp-layer PASS", r.stdout)
        self.assertNotIn("Fatal error", r.stderr)

    def test_story_contract(self):
        for s in ["Story 169", "Issue 267", "dry-run", "test2 only", "live",
                  "Ask Check Decide Save Pick", "Story ask:",
                  "- ASK:", "- CHECK:", "- DECIDE:", "- SAVE:", "- PICK:",
                  "policy/gates.json", "chilly_reseller",
                  "no truthy", "Fixture proof is not live"]:
            self.assertIn(s, STORY)


if __name__ == "__main__":
    unittest.main()
