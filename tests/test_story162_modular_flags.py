"""Story 162: modular feature flags, off by default, dependencies in code."""
import pathlib
import re
import unittest

R = pathlib.Path(__file__).resolve().parents[1]
P = R / "wp-content/plugins/chilly-sweeproute"


def read(p):
    return p.read_text() if p.exists() else ""


CORE = read(P / "src/SweepRouteCore.php")
GW = read(P / "src/Gateway.php")
WH = read(P / "src/Webhook.php")
BLOCKS = read(P / "src/Blocks.php")
MAIN = read(P / "chilly-sweeproute.php")
FIXTURES = read(P / "tests/run-fixtures.php")
STORY = read(R / "stories/STORY-162-modular-flags.md")
ALL = CORE + GW + WH + BLOCKS + MAIN

CONSTANTS = [
    "CHILLY_SWEEPROUTE_MODULE_OPERATOR_CLIENT",
    "CHILLY_SWEEPROUTE_MODULE_GATEWAY",
    "CHILLY_SWEEPROUTE_MODULE_WEBHOOK",
    "CHILLY_SWEEPROUTE_MODULE_BLOCKS",
]


class TestModularFlags(unittest.TestCase):
    def test_story_contract_present(self):
        self.assertIn("Story 162", STORY)
        self.assertIn("## Ask Check Decide Save Pick", STORY)
        for name in CONSTANTS:
            self.assertIn(name, STORY, name)

    def test_flag_constants_named_in_main(self):
        for name in CONSTANTS:
            self.assertIn(name, MAIN, name)

    def test_pure_resolver_in_core(self):
        self.assertIn("function modules_from", CORE)
        self.assertIn("function module_enabled", CORE)

    def test_main_reads_constants_only(self):
        self.assertIn("function chilly_sweeproute_module_enabled", MAIN)
        # Flags are read through defined()/constant() only: no option,
        # filter or request path may enable a module.
        resolver = MAIN.split("function chilly_sweeproute_module_enabled", 1)[-1]
        resolver = resolver.split("\nfunction ", 1)[0]
        for bad in ["get_option", "apply_filters", "$_GET", "$_POST",
                    "$_REQUEST", "$_COOKIE"]:
            self.assertNotIn(bad, resolver, bad)
        self.assertIn("defined(", MAIN)
        self.assertIn("constant(", MAIN)

    def test_exactly_boolean_true_enables(self):
        # The resolver must compare strictly to true, never truthiness.
        self.assertRegex(CORE, r"true\s*===\s*\(?\s*\$flags\[")
        self.assertNotRegex(CORE, r"\(bool\)\s*\$flags")

    def test_dependencies_enforced_in_resolver(self):
        body = CORE.split("function modules_from", 1)[-1].split(
            "\n\tpublic static function", 1)[0]
        self.assertIn("'gateway'", body)
        self.assertIn("'operator_client'", body)
        self.assertIn("'blocks'", body)
        self.assertIn("'webhook'", body)

    def test_registrations_gated_in_init(self):
        init = MAIN.split("function chilly_sweeproute_init", 1)[-1]
        self.assertIn("chilly_sweeproute_module_enabled( 'gateway' )", init)
        self.assertIn("chilly_sweeproute_module_enabled( 'webhook' )", init)
        self.assertIn("chilly_sweeproute_module_enabled( 'blocks' )", init)
        # Gateway and webhook files are required only inside their gate.
        self.assertLess(init.index("'gateway'"),
                        init.index("src/Gateway.php"))
        self.assertLess(init.index("'webhook'"),
                        init.index("src/Webhook.php"))

    def test_blocks_compatibility_gated(self):
        before = MAIN.split("before_woocommerce_init", 1)[-1].split(
            "plugins_loaded", 1)[0]
        self.assertIn("chilly_sweeproute_module_enabled( 'blocks' )", before)
        self.assertLess(before.index("'blocks'"),
                        before.index("cart_checkout_blocks"))

    def test_gateway_rechecks_modules(self):
        self.assertIn("chilly_sweeproute_module_enabled( 'gateway' )", GW)
        self.assertIn(
            "chilly_sweeproute_module_enabled( 'operator_client' )", GW)
        # The outbound operator call sits after the module re-check.
        process = GW.split("function process_payment", 1)[-1]
        self.assertLess(process.index("'operator_client'"),
                        process.index("wp_safe_remote_post"))

    def test_webhook_rechecks_module(self):
        self.assertIn("chilly_sweeproute_module_enabled( 'webhook' )", WH)
        register = WH.split("function register_routes", 1)[-1].split(
            "function handle", 1)[0]
        self.assertLess(register.index("'webhook'"),
                        register.index("register_rest_route"))

    def test_blocks_rechecks_modules(self):
        self.assertIn("chilly_sweeproute_module_enabled( 'blocks' )", BLOCKS)

    def test_no_default_on_anywhere(self):
        # No flag constant is defined by the plugin itself, so the
        # shipped default is all modules off.
        for name in CONSTANTS:
            self.assertNotRegex(
                ALL, r"define\(\s*'" + name + r"'", name)

    def test_operator_only_rules_unchanged(self):
        self.assertIn("operator-testnet.blackbyte.net", ALL)
        self.assertIn("is_cloud_host", CORE)
        self.assertIn("X-API-Key", GW)

    def test_fixture_matrix_present(self):
        # Executed by the Story 160 fixture harness in CI (php 8.3).
        for case in [
            "modules off profile",
            "modules minimal profile",
            "modules all profile",
            "modules gateway off removes blocks",
            "modules operator off removes gateway and blocks",
            "modules webhook off alone",
            "modules blocks off alone",
            "modules webhook drain alone",
            "modules blocks without gateway refused",
            "modules gateway without operator refused",
            "modules string flag refused",
            "modules unknown module off",
            "modules unknown flag key ignored",
        ]:
            self.assertIn(case, FIXTURES, case)


if __name__ == "__main__":
    unittest.main()
