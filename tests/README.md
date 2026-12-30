# Tests

Draws, refunds, checkout limits, admin screens and (if present) the theme.

**The test site's database is wiped repeatedly. Never point this at a real site.**

Needs PHP, MariaDB/MySQL with its client tools, and WP-CLI.

1. Install WordPress and WooCommerce in an empty directory and complete the install.
2. Mark it as disposable: `touch /path/to/site/.wpraffle-test-site`
3. Run: `WPR_TEST_WP=/path/to/site WP_CLI=/path/to/wp-cli.phar tests/run.sh`

The theme tests run when the theme is checked out next to the plugin, or at `WPR_THEME_DIR`.
