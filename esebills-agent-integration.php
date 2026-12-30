<?php
/**
 * Plugin Name:       EseBills Agent Integration
 * Plugin URI:        https://esebills.co.zw
 * Description:       Integrates EseBills Agent API to sell airtime, data, utility tokens — all payments via Pesepay.
 * Version:           1.3.0
 * Author:            EseBills Agent Integration
 * Text Domain:       esebills-agent-integration
 * License:           GPL-2.0+
 */

if (!defined('ABSPATH')) {
    exit;
}

define('ESEBILLS_API_BASE_URL', 'https://api.esebills.co.zw');

/**
 * Class EseBills_API_Service
 * Handles API calls to EseBills backend.
 */
class EseBills_API_Service {

    private static function get_api_key() {
        return get_option('esebills_api_key', '');
    }

    private static function request($endpoint, $method = 'GET', $body = null) {
        $api_key = self::get_api_key();

        if (empty($api_key)) {
            return new WP_Error('missing_api_key', __('EseBills API key is not configured in settings.', 'esebills-agent-integration'));
        }

        $args = array(
            'method'  => $method,
            'timeout' => 30,
            'headers' => array(
                'X-API-Key'    => $api_key,
                'Content-Type' => 'application/json',
            ),
        );

        if ($body !== null && in_array($method, array('POST', 'PUT', 'PATCH'), true)) {
            $args['body'] = wp_json_encode($body);
        }

        $url = ESEBILLS_API_BASE_URL . $endpoint;
        $response = wp_remote_request($url, $args);

        if (is_wp_error($response)) {
            return $response;
        }

        $status_code = wp_remote_retrieve_response_code($response);
        $data        = json_decode(wp_remote_retrieve_body($response), true);

        if ($status_code >= 400) {
            $message = isset($data['message']) ? $data['message'] : __('An HTTP error occurred.', 'esebills-agent-integration');
            return new WP_Error('api_error', $message, array('status' => $status_code));
        }

        return $data;
    }

    /**
     * List Products
     */
    public static function get_products($country_code = '') {
        $endpoint = '/v1/agent-api/products';
        if (!empty($country_code)) {
            $endpoint = add_query_arg('countryCode', sanitize_text_field($country_code), $endpoint);
        }
        return self::request($endpoint, 'GET');
    }

    /**
     * Get Product Requirements
     */
    public static function get_product_requirements($product_code) {
        $endpoint = '/v1/agent-api/products/' . urlencode($product_code);
        return self::request($endpoint, 'GET');
    }

    /**
     * Validate Customer Details
     */
    public static function validate_customer($payload) {
        return self::request('/v1/agent-api/product-validations', 'POST', $payload);
    }

    /**
     * Sell a Product (Payment & Fulfilment)
     */
    public static function process_payment($payload) {
        return self::request('/v1/agent-api/product-payment', 'POST', $payload);
    }
}

/**
 * Class EseBills_Checkout_Guard
 *
 * The checkout form is public but pays with the agent's API key, so without
 * these checks any script can use the site to start purchases. A nonce does
 * not help: every logged-out visitor gets the same one.
 */
class EseBills_Checkout_Guard {

    const ATTEMPTS_PER_IP       = 10; // Per 10 minutes.
    const ORDERS_PER_PHONE      = 3;  // Per hour.
    const ORDERS_PER_RECIPIENT  = 5;  // Per day.
    const SITEVERIFY_URL        = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    /** Fields that name who an order is for. The shared ZETDC main meter of an Intel sub-meter is not one. */
    private static $recipient_fields = array(
        'meternumber', 'intelmeternumber', 'accountnumber', 'membernumber', 'policynumber', 'recipientemail',
        'targetmobile', 'targetphonenumber', 'recipientphonenumber', 'mobilenumber', 'msisdn',
    );

    /** Values that many customers share, so they do not tell recipients apart on their own. */
    private static $shared_fields = array('productcode', 'productname', 'campaignid', 'months', 'zesameternumber', 'councilcode');

    /** Cloudflare's edge ranges, from https://www.cloudflare.com/ips */
    private static $cloudflare = array(
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22',
        '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
        '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
        '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32',
        '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
    );

    public static function site_key() {
        return trim((string) get_option('esebills_turnstile_site_key', ''));
    }

    private static function secret_key() {
        return trim((string) get_option('esebills_turnstile_secret_key', ''));
    }

    public static function turnstile_enabled() {
        return self::site_key() !== '' && self::secret_key() !== '';
    }

    /**
     * Checks a submitted order before it is sent to EseBills.
     *
     * @param array $declared The product's own fields, from the product API.
     * @return true|WP_Error
     */
    public static function check($product_code, $phone, $req_fields, $declared) {
        $ip = self::client_ip();

        // Every attempt counts against the address, even one that fails.
        $over = self::uses('ip', self::ip_bucket($ip)) >= self::ATTEMPTS_PER_IP;
        self::record('ip', self::ip_bucket($ip), 10 * MINUTE_IN_SECONDS);
        if ($over) {
            return new WP_Error('esebills_limit', __('Too many purchase attempts from your network. Please wait a few minutes and try again.', 'esebills-agent-integration'));
        }

        $human = self::verify_turnstile($ip);
        if (is_wp_error($human)) {
            return $human;
        }

        $digits = preg_replace('/\D/', '', $phone);
        if (strlen($digits) < 9) {
            return new WP_Error('esebills_phone', __('Please enter a valid phone number.', 'esebills-agent-integration'));
        }
        if (self::uses('phone', substr($digits, -9)) >= self::ORDERS_PER_PHONE) {
            return new WP_Error('esebills_limit', __('Too many orders for this phone number. Please try again later.', 'esebills-agent-integration'));
        }

        foreach (self::recipients($product_code, $req_fields, $declared) as $recipient) {
            if (self::uses('to', $recipient) >= self::ORDERS_PER_RECIPIENT) {
                return new WP_Error('esebills_limit', __('This meter, account or number has reached today\'s purchase limit. Please try again tomorrow.', 'esebills-agent-integration'));
            }
        }

        return true;
    }

    /** After EseBills accepted an order: counts it against the phone and the recipient. */
    public static function started($product_code, $phone, $req_fields, $declared) {
        self::record('phone', substr(preg_replace('/\D/', '', $phone), -9), HOUR_IN_SECONDS);
        foreach (self::recipients($product_code, $req_fields, $declared) as $recipient) {
            self::record('to', $recipient, DAY_IN_SECONDS);
        }
    }

    private static function verify_turnstile($ip) {
        if (!self::turnstile_enabled()) {
            return true;
        }

        $refused = new WP_Error('esebills_turnstile', __('Please complete the security check and try again.', 'esebills-agent-integration'));
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce is verified by the caller.
        $token = isset($_POST['cf-turnstile-response']) && is_string($_POST['cf-turnstile-response']) ? sanitize_text_field(wp_unslash($_POST['cf-turnstile-response'])) : '';
        if ($token === '' || strlen($token) > 2048) {
            return $refused;
        }

        $response = wp_remote_post(self::SITEVERIFY_URL, array(
            'timeout' => 5,
            'body'    => array(
                'secret'   => self::secret_key(),
                'response' => $token,
                'remoteip' => $ip,
            ),
        ));
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            return $refused;
        }

        $result = json_decode(wp_remote_retrieve_body($response), true);
        $host   = strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST));
        if (empty($result['success'])
            || !isset($result['hostname']) || strtolower($result['hostname']) !== $host
            || !isset($result['action']) || $result['action'] !== 'checkout') {
            return $refused;
        }
        return true;
    }

    /** Keeps only the fields the product asks for, so nothing made up is counted or sent on. */
    public static function known_fields($req_fields, $declared) {
        $names   = wp_list_pluck($declared, 'name');
        $names[] = 'ProductCode';
        return array_intersect_key($req_fields, array_flip($names));
    }

    /**
     * Who an order is for, as one or more keys that are each limited. Each known
     * recipient field counts on its own, and so do the product's required fields
     * together, so changing the other fields does not look like a new recipient.
     */
    private static function recipients($product_code, $req_fields, $declared) {
        $keys = array();
        $all  = array();
        foreach ($req_fields as $name => $value) {
            $name  = strtolower((string) $name);
            $value = strtolower(preg_replace('/[^\p{L}\p{N}]+/u', '', (string) $value));
            if ($value === '' || $name === 'productcode' || $name === 'productname') {
                continue;
            }
            // The same phone can be written 077..., 26377... or +26377...
            if (preg_match('/mobile|phone|msisdn/', $name) && preg_match('/^\d{9,}$/', $value)) {
                $value = substr($value, -9);
            }
            $all[$name] = $value;
            if (in_array($name, self::$recipient_fields, true)) {
                $keys[] = $value;
            }
        }

        $required = array();
        foreach ($declared as $field) {
            $name = strtolower($field['name']);
            $type = isset($field['type']) ? strtoupper($field['type']) : '';
            if (empty($field['optional']) && isset($all[$name]) && !in_array($name, self::$shared_fields, true)
                && !in_array($type, array('BOOLEAN', 'DROPDOWN', 'DATE'), true)) {
                $required[$name] = $all[$name];
            }
        }
        ksort($required);
        $keys[] = implode('|', $required);

        $keys = array_unique(array_filter($keys, 'strlen'));
        if (empty($keys) && !empty($all)) {
            // Nothing tells us which field is the recipient: use them all.
            ksort($all);
            $keys[] = implode('|', $all);
        }
        foreach ($keys as $i => $key) {
            $keys[$i] = strtoupper($product_code) . '|' . $key;
        }
        return $keys;
    }

    private static function counter($type, $value) {
        $entry = get_transient('esebills_' . $type . '_' . md5($value));
        return is_array($entry) && $entry['until'] > time() ? $entry : null;
    }

    private static function uses($type, $value) {
        $entry = self::counter($type, $value);
        return $entry === null ? 0 : $entry['count'];
    }

    /** Adds one use of a key, in a fixed window that starts with its first use. */
    private static function record($type, $value, $window) {
        $entry = self::counter($type, $value);
        if ($entry === null) {
            $entry = array('count' => 0, 'until' => time() + $window);
        }
        $entry['count']++;
        set_transient('esebills_' . $type . '_' . md5($value), $entry, max(1, $entry['until'] - time()));
    }

    /**
     * The visitor's address. Forwarding headers are believed only from our own
     * proxy or from Cloudflare, so a visitor cannot pick their own address.
     */
    public static function client_ip() {
        $ip = self::server_ip('REMOTE_ADDR');
        if ($ip !== '' && !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            $hop = self::server_ip('HTTP_X_REAL_IP');
            if ($hop === '') {
                $hop = self::server_ip('HTTP_X_FORWARDED_FOR');
            }
            $ip = $hop !== '' ? $hop : $ip;
        }
        foreach (self::$cloudflare as $range) {
            if (self::in_range($ip, $range)) {
                $visitor = self::server_ip('HTTP_CF_CONNECTING_IP');
                return $visitor !== '' ? $visitor : $ip;
            }
        }
        return $ip;
    }

    /** The last address in a server variable, or '' when it is not an IP address. */
    private static function server_ip($name) {
        if (!isset($_SERVER[$name])) {
            return '';
        }
        $parts = explode(',', sanitize_text_field(wp_unslash($_SERVER[$name])));
        $ip    = trim(end($parts));
        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
    }

    /** One IPv6 customer holds a whole /64, so it counts as one address. */
    private static function ip_bucket($ip) {
        return strpos($ip, ':') !== false ? bin2hex(substr(inet_pton($ip), 0, 8)) : $ip;
    }

    private static function in_range($ip, $range) {
        list($network, $bits) = explode('/', $range);
        $ip      = $ip === '' ? false : inet_pton($ip);
        $network = inet_pton($network);
        if ($ip === false || strlen($ip) !== strlen($network)) {
            return false;
        }
        $bytes = intdiv((int) $bits, 8);
        $rest  = (int) $bits % 8;
        if (substr($ip, 0, $bytes) !== substr($network, 0, $bytes)) {
            return false;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;
        return $rest === 0 || (ord($ip[$bytes]) & $mask) === (ord($network[$bytes]) & $mask);
    }
}

/**
 * Admin Settings Menu
 */
class EseBills_Admin_Settings {

    public function __construct() {
        add_action('admin_menu', array($this, 'add_menu_page'));
        add_action('admin_init', array($this, 'register_settings'));
        add_action('admin_notices', array($this, 'warn_unprotected_checkout'));
    }

    public function add_menu_page() {
        add_options_page(
            __('EseBills Settings', 'esebills-agent-integration'),
            __('EseBills Agent', 'esebills-agent-integration'),
            'manage_options',
            'esebills-agent-settings',
            array($this, 'render_settings_page')
        );
    }

    public function register_settings() {
        register_setting('esebills_options_group', 'esebills_api_key', array(
            'type'              => 'string',
            'sanitize_callback' => 'sanitize_text_field',
            'default'           => '',
        ));
        foreach (array('esebills_turnstile_site_key', 'esebills_turnstile_secret_key') as $option) {
            register_setting('esebills_options_group', $option, array(
                'type'              => 'string',
                'sanitize_callback' => 'sanitize_text_field',
                'default'           => '',
            ));
        }
    }

    public function warn_unprotected_checkout() {
        if (!current_user_can('manage_options') || get_option('esebills_api_key', '') === '' || EseBills_Checkout_Guard::turnstile_enabled()) {
            return;
        }
        echo '<div class="notice notice-warning"><p>'
            . esc_html__('EseBills: your checkout has no security check, so bots can submit orders with your API key. Add your Cloudflare Turnstile keys.', 'esebills-agent-integration')
            . ' <a href="' . esc_url(admin_url('options-general.php?page=esebills-agent-settings')) . '">' . esc_html__('Open settings', 'esebills-agent-integration') . '</a></p></div>';
    }

    public function render_settings_page() {
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('EseBills Agent Settings', 'esebills-agent-integration'); ?></h1>
            <form method="post" action="options.php">
                <?php
                settings_fields('esebills_options_group');
                do_settings_sections('esebills_options_group');
                ?>
                <table class="form-table">
                    <tr valign="top">
                        <th scope="row"><?php esc_html_e('Agent API Key (X-API-Key)', 'esebills-agent-integration'); ?></th>
                        <td>
                            <input type="password" name="esebills_api_key" value="<?php echo esc_attr(get_option('esebills_api_key')); ?>" class="regular-text" />
                            <p class="description"><?php esc_html_e('Enter your live API key generated from your EseBills agent dashboard.', 'esebills-agent-integration'); ?></p>
                        </td>
                    </tr>
                    <tr valign="top">
                        <th scope="row"><?php esc_html_e('Turnstile site key', 'esebills-agent-integration'); ?></th>
                        <td>
                            <input type="text" name="esebills_turnstile_site_key" value="<?php echo esc_attr(get_option('esebills_turnstile_site_key')); ?>" class="regular-text" />
                        </td>
                    </tr>
                    <tr valign="top">
                        <th scope="row"><?php esc_html_e('Turnstile secret key', 'esebills-agent-integration'); ?></th>
                        <td>
                            <input type="password" name="esebills_turnstile_secret_key" value="<?php echo esc_attr(get_option('esebills_turnstile_secret_key')); ?>" class="regular-text" autocomplete="off" />
                            <p class="description"><?php esc_html_e('From Cloudflare > Turnstile, for this site\'s hostname. With both keys set, every order must pass the security check.', 'esebills-agent-integration'); ?></p>
                        </td>
                    </tr>
                </table>
                <?php submit_button(); ?>
            </form>
        </div>
        <?php
    }
}
new EseBills_Admin_Settings();

/**
 * Enqueue frontend styles.
 */
function esebills_enqueue_styles() {
    $post = get_post();
    if ($post && (has_shortcode($post->post_content, 'esebills_checkout') || has_shortcode($post->post_content, 'esebills_products'))) {
        wp_enqueue_style('esebills-brand', plugin_dir_url(__FILE__) . 'assets/brand.css', array(), '1.1.0');
    }
}
add_action('wp_enqueue_scripts', 'esebills_enqueue_styles');

/**
 * Shortcode to Render Product Purchase Form
 * Usage: [esebills_checkout product_code="ECONET_BUNDLES_USD"]
 *
 * When product_code is omitted, the shortcode reads it from the URL (?product_code=XXXX).
 * Add this shortcode to your checkout page. Link to it from [esebills_products].
 */
function esebills_checkout_shortcode($atts) {
    $attributes = shortcode_atts(array(
        'product_code' => '',
    ), $atts, 'esebills_checkout');

    $product_code = sanitize_text_field($attributes['product_code']);

    if (empty($product_code) && isset($_GET['product_code'])) {
        $product_code = sanitize_text_field(wp_unslash($_GET['product_code']));
    }

    if (empty($product_code)) {
        $back = '';
        if (isset($_SERVER['HTTP_REFERER'])) {
            $referer = sanitize_text_field(wp_unslash($_SERVER['HTTP_REFERER']));
            $back = '<a href="' . esc_url($referer) . '" class="esebills-back-link">&larr; ' . esc_html__('Back to products', 'esebills-agent-integration') . '</a>';
        }
        return '<div class="esebills-checkout esebills-checkout--empty"><div class="esebills-checkout-header"><p>' . esc_html__('No product selected.', 'esebills-agent-integration') . '</p></div><div class="esebills-form">' . $back . '</div></div>';
    }

    $data = EseBills_API_Service::get_product_requirements($product_code);

    if (is_wp_error($data)) {
        return '<p>' . esc_html($data->get_error_message()) . '</p>';
    }

    $product         = $data['product'];
    $required_fields = isset($data['requiredFields']) ? $data['requiredFields'] : array();
    $options         = isset($data['purchaseOptions']) ? $data['purchaseOptions'] : array();

    $output = '';
    $request_method = isset($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : '';
    if ($request_method === 'POST' && isset($_POST['esebills_submit_payment'])) {
        if (!isset($_POST['esebills_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['esebills_nonce'])), 'esebills_payment_action')) {
            $output .= '<div class="esebills-notice esebills-error"><p>' . esc_html__('Security check failed.', 'esebills-agent-integration') . '</p></div>';
        } else {
            $email          = isset($_POST['email']) ? sanitize_email(wp_unslash($_POST['email'])) : '';
            $phone          = isset($_POST['phone_number']) ? sanitize_text_field(wp_unslash($_POST['phone_number'])) : '';
            $amount         = isset($_POST['amount']) ? floatval(wp_unslash($_POST['amount'])) : 0;
            $currency       = isset($_POST['currency_code']) ? sanitize_text_field(wp_unslash($_POST['currency_code'])) : '';

            $req_fields = array();
            if (isset($_POST['required_fields']) && is_array($_POST['required_fields'])) {
                $posted_req = array_map('sanitize_text_field', wp_unslash($_POST['required_fields']));
                foreach ($posted_req as $key => $val) {
                    $req_fields[sanitize_text_field($key)] = $val;
                }
            }

            $req_fields = EseBills_Checkout_Guard::known_fields($req_fields, $required_fields);

            $payload = array(
                'email'                         => $email,
                'phoneNumber'                   => $phone,
                'amount'                        => $amount,
                'currencyCode'                  => $currency,
                'productCode'                   => $product_code,
                'paymentMethodCode'             => 'PESEPAY',
                'returnUrl'                     => esc_url_raw(get_permalink()),
                'paymentNotificationSms'        => true,
                'productPaymentNotificationSms' => true,
                'paymentMethodRequiredFields'   => new stdClass(),
                'productRequiredFields'         => $req_fields
            );

            $allowed = EseBills_Checkout_Guard::check($product_code, $phone, $req_fields, $required_fields);
            $result  = is_wp_error($allowed) ? $allowed : EseBills_API_Service::process_payment($payload);
            if (!is_wp_error($result)) {
                EseBills_Checkout_Guard::started($product_code, $phone, $req_fields, $required_fields);
            }

            if (is_wp_error($result)) {
                $output .= '<div class="esebills-notice esebills-error"><p>' . esc_html($result->get_error_message()) . '</p></div>';
            } else {
                if (isset($result['status']) && $result['status'] === 'SUCCESS') {
                    $output .= '<div class="esebills-notice esebills-success"><p>' . esc_html__('Transaction successful! Ref: ', 'esebills-agent-integration') . esc_html($result['transactionReference']) . '</p></div>';
                    if (!empty($result['fulfilment']['message'])) {
                        $output .= '<blockquote class="esebills-fulfilment">' . esc_html($result['fulfilment']['message']) . '</blockquote>';
                    }
                } elseif (!empty($result['redirectUrl'])) {
                    $redirect_url = esc_url_raw($result['redirectUrl']);
                    $output .= '<noscript><meta http-equiv="refresh" content="0;url=' . esc_attr($redirect_url) . '"></noscript>';
                    $output .= '<script>window.location.replace(' . wp_json_encode($redirect_url) . ');</script>';
                    /* translators: %s: HTML link to the payment provider. */
                    $output .= '<p>' . sprintf(
                        esc_html__('Redirecting to payment provider... If you are not redirected, %s.', 'esebills-agent-integration'),
                        '<a href="' . esc_url($redirect_url) . '">' . esc_html__('click here', 'esebills-agent-integration') . '</a>'
                    ) . '</p>';
                } else {
                    $output .= '<div class="esebills-notice esebills-warning"><p>' . esc_html__('Transaction submitted, status: ', 'esebills-agent-integration') . esc_html($result['status']) . '</p></div>';
                }
            }
        }
    }

    if (EseBills_Checkout_Guard::turnstile_enabled()) {
        // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Cloudflare serves one unversioned script.
        wp_enqueue_script('esebills-turnstile', 'https://challenges.cloudflare.com/turnstile/v0/api.js', array(), null, true);
    }

    ob_start();
    ?>
    <div class="esebills-checkout">
        <div class="esebills-checkout-header">
            <h3><?php echo esc_html($product['name']); ?></h3>
            <p><?php echo esc_html($product['description']); ?></p>
        </div>

        <?php echo $output; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped values server-side. ?>

        <form method="post" class="esebills-form">
            <?php wp_nonce_field('esebills_payment_action', 'esebills_nonce'); ?>

            <div class="esebills-field">
                <label for="esebills-email"><?php esc_html_e('Email Address', 'esebills-agent-integration'); ?></label>
                <input type="email" id="esebills-email" name="email" required />
            </div>

            <div class="esebills-field">
                <label for="esebills-phone"><?php esc_html_e('Phone Number', 'esebills-agent-integration'); ?></label>
                <input type="text" id="esebills-phone" name="phone_number" placeholder="263771234567" required />
                <span class="esebills-hint"><?php esc_html_e('International format, e.g. 263771234567', 'esebills-agent-integration'); ?></span>
            </div>

            <?php if (!empty($options)) : ?>
                <div class="esebills-field">
                    <label for="esebills-option"><?php esc_html_e('Select Option', 'esebills-agent-integration'); ?></label>
                    <select id="esebills-option" name="required_fields[ProductCode]" required>
                        <?php foreach ($options as $opt) : ?>
                            <option value="<?php echo esc_attr($opt['code']); ?>"
                                    data-amount="<?php echo esc_attr($opt['amount']); ?>"
                                    data-currency="<?php echo esc_attr($opt['currencyCode']); ?>">
                                <?php echo esc_html($opt['name'] . ' — ' . $opt['currencyCode'] . ' ' . number_format($opt['amount'], 2)); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <input type="hidden" name="amount" id="esebills-amount" value="<?php echo esc_attr($options[0]['amount']); ?>" />
                <input type="hidden" name="currency_code" id="esebills-currency" value="<?php echo esc_attr($options[0]['currencyCode']); ?>" />
            <?php else : ?>
                <div class="esebills-field">
                    <label for="esebills-amount"><?php esc_html_e('Amount', 'esebills-agent-integration'); ?></label>
                    <input type="number" id="esebills-amount" step="0.01" min="<?php echo esc_attr($product['minimumAmount']); ?>" name="amount" required />
                </div>
                <input type="hidden" name="currency_code" value="<?php echo esc_attr($product['currencyCode']); ?>" />
            <?php endif; ?>

            <?php foreach ($required_fields as $field) : ?>
                <?php if ($field['name'] === 'ProductCode') continue; ?>
                <div class="esebills-field">
                    <label for="esebills-field-<?php echo esc_attr($field['name']); ?>">
                        <?php echo esc_html($field['displayName']); ?>
                        <?php if (!$field['optional']) : ?><span class="esebills-required">*</span><?php endif; ?>
                    </label>
                    <input type="text" id="esebills-field-<?php echo esc_attr($field['name']); ?>"
                           name="required_fields[<?php echo esc_attr($field['name']); ?>]"
                           <?php echo $field['optional'] ? '' : 'required'; ?> />
                    <?php if (!empty($field['hint'])) : ?>
                        <span class="esebills-hint"><?php echo esc_html($field['hint']); ?></span>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>

            <div class="esebills-payment-info">
                <p><?php esc_html_e('Payment is processed securely via Pesepay (card / mobile money).', 'esebills-agent-integration'); ?></p>
            </div>

            <?php if (EseBills_Checkout_Guard::turnstile_enabled()) : ?>
                <div class="cf-turnstile" data-sitekey="<?php echo esc_attr(EseBills_Checkout_Guard::site_key()); ?>" data-action="checkout"></div>
            <?php endif; ?>

            <div class="esebills-submit">
                <button type="submit" name="esebills_submit_payment" class="esebills-btn">
                    <?php esc_html_e('Pay with Pesepay', 'esebills-agent-integration'); ?>
                </button>
            </div>
        </form>
    </div>

    <script>
    (function() {
        var select = document.getElementById('esebills-option');
        if (select) {
            select.addEventListener('change', function() {
                var opt = this.options[this.selectedIndex];
                document.getElementById('esebills-amount').value = opt.getAttribute('data-amount');
                document.getElementById('esebills-currency').value = opt.getAttribute('data-currency');
            });
        }
    })();
    </script>
    <?php
    return ob_get_clean();
}
add_shortcode('esebills_checkout', 'esebills_checkout_shortcode');

/**
 * Shortcode to list all available products grouped by category.
 * Usage: [esebills_products country="ZW" checkout_url="https://example.com/checkout/"]
 *
 * Each product links to the checkout page with ?product_code=CODE in the URL.
 * When checkout_url is omitted, links point to the current page (works if
 * [esebills_checkout] is on the same page).
 *
 * When this shortcode is on the same page as [esebills_checkout] and the URL
 * contains ?product_code=XXXX, the catalog is replaced with the checkout form
 * so the customer sees the product purchase form instead of the product grid.
 */
function esebills_products_shortcode($atts) {
    $attributes = shortcode_atts(array(
        'country'       => '',
        'checkout_url'  => '',
    ), $atts, 'esebills_products');

    $country      = sanitize_text_field($attributes['country']);
    $checkout_url = esc_url($attributes['checkout_url']);

    if (empty($checkout_url) && isset($_SERVER['REQUEST_URI'])) {
        $request_uri = esc_url_raw(wp_unslash($_SERVER['REQUEST_URI']));
        if (false !== strpos($request_uri, 'product_code=')) {
            return esebills_checkout_shortcode(array());
        }
    }

    $products = EseBills_API_Service::get_products($country);

    if (is_wp_error($products)) {
        return '<div class="esebills-notice esebills-error"><p>' . esc_html($products->get_error_message()) . '</p></div>';
    }

    if (empty($products)) {
        return '<div class="esebills-notice esebills-warning"><p>' . esc_html__('No products available at this time.', 'esebills-agent-integration') . '</p></div>';
    }

    if (empty($checkout_url)) {
        $checkout_url = get_permalink();
    }

    $categories = array();
    foreach ($products as $product) {
        $cat = !empty($product['category']) ? $product['category'] : __('Other', 'esebills-agent-integration');
        $categories[$cat][] = $product;
    }

    ob_start();
    ?>
    <div class="esebills-catalog">
        <?php foreach ($categories as $category => $items) : ?>
            <div class="esebills-category">
                <div class="esebills-category-header">
                    <h3><?php echo esc_html($category); ?></h3>
                    <span class="esebills-category-count"><?php echo count($items); ?></span>
                </div>
                <div class="esebills-category-items">
                    <?php foreach ($items as $product) : ?>
                        <?php
                        $url = add_query_arg('product_code', urlencode($product['productCode']), $checkout_url);
                        ?>
                        <a href="<?php echo esc_url($url); ?>" class="esebills-product-card">
                            <div class="esebills-product-card-body">
                                <h4><?php echo esc_html($product['name']); ?></h4>
                                <p><?php echo esc_html($product['description']); ?></p>
                            </div>
                            <div class="esebills-product-card-footer">
                                <span class="esebills-product-price">
                                    <?php echo esc_html($product['currencyCode'] . ' ' . number_format($product['minimumAmount'], 2)); ?>+
                                </span>
                                <span class="esebills-product-select"><?php esc_html_e('Buy', 'esebills-agent-integration'); ?> &rarr;</span>
                            </div>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
    <?php
    return ob_get_clean();
}
add_shortcode('esebills_products', 'esebills_products_shortcode');
