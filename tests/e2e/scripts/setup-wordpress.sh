#!/bin/bash
# WordPress E2E Test Setup Script
# Sets up WordPress with the PAUSATF Results Manager plugin for testing

set -euo pipefail

: "${DB_HOST:?required}" "${DB_USER:?required}" "${DB_PASSWORD:?required}"
: "${WP_URL:?required}" "${WP_ADMIN_USERNAME:?required}" "${WP_ADMIN_PASSWORD:?required}"

wait_for() {
    local attempt
    for ((attempt = 1; attempt <= 60; attempt++)); do
        if "$@" >/dev/null 2>&1; then
            return 0
        fi
        sleep 2
    done
    echo "Timed out waiting for $1" >&2
    return 1
}

echo "=== PAUSATF Results Manager E2E Test Setup ==="

# Probe with PHP's mysqli, the driver WordPress itself uses. The MariaDB client
# in the wordpress:cli image rejects MySQL's self-signed certificate and has no
# caching_sha2_password plugin, so it cannot log in to MySQL 8.4 or newer.
mysql_ready() {
    # shellcheck disable=SC2016 # PHP variables, not shell expansions
    php -r '
        mysqli_report(MYSQLI_REPORT_OFF);
        $db = mysqli_init();
        $db->options(MYSQLI_OPT_CONNECT_TIMEOUT, 3);
        exit(@$db->real_connect(getenv("DB_HOST"), getenv("DB_USER"), getenv("DB_PASSWORD")) ? 0 : 1);
    '
}

# Wait for MySQL to be ready
echo "Waiting for MySQL..."
wait_for mysql_ready
echo "MySQL is ready!"

# Wait for WordPress to be ready
echo "Waiting for WordPress..."
wait_for curl --fail --silent --max-time 3 "$WP_URL"
echo "WordPress is ready!"

# Install WordPress if not already installed
if ! wp core is-installed --path=/var/www/html --allow-root 2>/dev/null; then
    echo "Installing WordPress..."
    wp core install \
        --path=/var/www/html \
        --url="$WP_URL" \
        --title="PAUSATF Test Site" \
        --admin_user="$WP_ADMIN_USERNAME" \
        --admin_password="$WP_ADMIN_PASSWORD" \
        --admin_email="admin@pausatf.test" \
        --skip-email \
        --allow-root
    echo "WordPress installed!"
else
    echo "WordPress already installed."
fi

# Verify the test-only mail guard before exercising notification workflows.
wp eval 'if (true !== apply_filters("pre_wp_mail", null, [])) { WP_CLI::error("Mail suppression not loaded."); }' \
    --path=/var/www/html --allow-root

# Confirm the review test cannot fall through to a live results page.
wp eval 'if (!is_array(apply_filters("pre_http_request", false, [], "https://www.pausatf.org/data/2001/e2e-review.html"))) { WP_CLI::error("Source fixture not loaded."); }' \
    --path=/var/www/html --allow-root

# Configure WordPress for testing
echo "Configuring WordPress..."
wp option update permalink_structure '/%postname%/' --path=/var/www/html --allow-root
wp rewrite flush --path=/var/www/html --allow-root

# Activate the plugin
echo "Activating PAUSATF Results Manager plugin..."
if wp plugin is-installed pausatf-results-manager --path=/var/www/html --allow-root 2>/dev/null; then
    wp plugin activate pausatf-results-manager --path=/var/www/html --allow-root
    echo "Plugin activated!"
else
    echo "Plugin not found. Make sure it's mounted correctly." >&2
    exit 1
fi

# Create test pages
echo "Creating test pages..."
wp post create --post_type=page --post_title='Results' --post_status=publish --post_name=results --path=/var/www/html --allow-root
wp post create --post_type=page --post_title='Events' --post_status=publish --post_name=events --path=/var/www/html --allow-root
wp post create --post_type=page --post_title='Athletes' --post_status=publish --post_name=athletes --path=/var/www/html --allow-root
wp post create --post_type=page --post_title='Records' --post_status=publish --post_name=records --path=/var/www/html --allow-root

# Set up REST API
echo "Enabling REST API..."
wp option update show_on_front page --path=/var/www/html --allow-root

# Create test data
echo "Creating test data..."
wp eval "
// Create test event
\$event_data = array(
    'event_name' => 'PA State Championships',
    'event_date' => date('Y-m-d', strtotime('+30 days')),
    'event_location' => 'Philadelphia, PA',
    'event_type' => 'championship',
    'sanction_number' => '24-TEST-001'
);
update_option('pausatf_test_event', \$event_data);

\$existing_event = get_page_by_title(\$event_data['event_name'], OBJECT, 'pausatf_event');
if (!\$existing_event) {
    \$event_id = wp_insert_post(array(
        'post_type' => 'pausatf_event',
        'post_title' => \$event_data['event_name'],
        'post_status' => 'publish',
        'meta_input' => array(
            '_pausatf_event_date' => \$event_data['event_date'],
            '_pausatf_event_location' => \$event_data['event_location'],
            '_event_date' => \$event_data['event_date'],
            '_event_location' => \$event_data['event_location'],
        ),
    ));

    if (!is_wp_error(\$event_id) && \$event_id > 0) {
        wp_set_object_terms(\$event_id, \$event_data['event_type'], 'pausatf_event_type');
    }
}

// Create test athlete
\$athlete_data = array(
    'first_name' => 'Test',
    'last_name' => 'Athlete',
    'club' => 'Philadelphia TC',
    'gender' => 'M',
    'age_group' => 'Open'
);
update_option('pausatf_test_athlete', \$athlete_data);

echo 'Test data created!';
" --path=/var/www/html --allow-root

# Enable all plugin features for testing
echo "Enabling all plugin features..."
wp eval "
\$features = array(
    'runsignup_integration' => true,
    'strava_sync' => true,
    'club_manager' => true,
    'usatf_rules_engine' => true,
    'records_database' => true,
    'ranking_system' => true,
    'performance_tracker' => true,
    'rest_api' => true,
    'graphql_api' => true,
    'rdf_support' => true,
    'csv_importer' => true,
    'data_exporter' => true,
    'race_director_portal' => true
);
update_option('pausatf_features', \$features);
echo 'Features enabled!';
" --path=/var/www/html --allow-root

# Flush rewrite rules
wp rewrite flush --path=/var/www/html --allow-root

echo ""
echo "=== Setup Complete ==="
echo "WordPress URL: $WP_URL"
echo "Admin Username: $WP_ADMIN_USERNAME"
echo ""
