<?php
/**
 * Plugin Name: Orchestrate Payments for WooCommerce
 * Plugin URI: https://orchestrate.global/
 * Description: Accept payments using Orchestrate in WooCommerce.
 * Version: 1.0.0
 * Author: Your Name
 * Author URI: https://yourwebsite.com/
 * License: GPL2
 */

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * Load Gateway after plugins_loaded
 */
add_action('plugins_loaded', 'orchestrate_init_gateway_class');

function orchestrate_init_gateway_class() {
    if (!class_exists('WC_Payment_Gateway')) return;

    class WC_Gateway_Orchestrate extends WC_Payment_Gateway {

        public function __construct() {
            $this->id                 = 'orchestrate';
            $this->method_title       = 'Orchestrate Payments';
            $this->method_description = 'Accept payments securely using Orchestrate.';
            $this->icon               = ''; // TODO: add logo URL
            $this->has_fields         = false;

            // Load settings
            $this->init_form_fields();
            $this->init_settings();

            $this->title          = $this->get_option('title');
            $this->description    = $this->get_option('description');
            $this->api_key        = $this->get_option('api_key');
            $this->environment    = $this->get_option('environment', 'sandbox');
            $this->webhook_secret = $this->get_option('webhook_secret');

            add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'process_admin_options'));
        }

        public function init_form_fields() {
            $this->form_fields = array(
                'enabled' => array(
                    'title'   => 'Enable/Disable',
                    'type'    => 'checkbox',
                    'label'   => 'Enable Orchestrate Payments',
                    'default' => 'yes'
                ),
                'title' => array(
                    'title'       => 'Title',
                    'type'        => 'text',
                    'description' => 'Controls the title which the user sees during checkout.',
                    'default'     => 'Orchestrate',
                    'desc_tip'    => true,
                ),
                'description' => array(
                    'title'       => 'Description',
                    'type'        => 'textarea',
                    'description' => 'Controls the description the user sees during checkout.',
                    'default'     => 'Pay securely with Orchestrate.',
                ),
                'api_key' => array(
                    'title'       => 'API Key',
                    'type'        => 'text',
                    'description' => 'Your Orchestrate API key.',
                ),
                'webhook_secret' => array(
                    'title'       => 'Webhook Secret',
                    'type'        => 'text',
                    'description' => 'Secret key to validate incoming webhooks.',
                ),
                'environment' => array(
                    'title'       => 'Environment',
                    'type'        => 'select',
                    'description' => 'Choose between Sandbox and Production.',
                    'default'     => 'sandbox',
                    'options'     => array(
                        'sandbox'    => 'Sandbox',
                        'production' => 'Production',
                    ),
                ),
            );
        }

        public function process_payment($order_id) {
            $order = wc_get_order($order_id);

            $api_url = $this->environment === 'production'
                ? 'https://orchestrate.global/api/v1/payments'
                : 'https://sandbox.orchestrate.global/api/v1/payments';

            $body = array(
                'amount'      => floatval($order->get_total()),
                'currency'    => get_woocommerce_currency(),
                'mcc'         => 6012,
                'customer'    => array(
                    'name'  => $order->get_formatted_billing_full_name(),
                    'email' => $order->get_billing_email(),
                ),
                'description' => 'Payment for order #' . $order->get_id(),
                'success_url' => $this->get_return_url($order),
                'cancel_url'  => wc_get_checkout_url(),
                'metadata'    => array(
                    'order_id' => $order->get_id(),
                ),
                'expires_in'  => 3600,
            );

            $response = wp_remote_post($api_url, array(
                'headers' => array(
                    'Authorization' => 'Bearer ' . $this->api_key,
                    'Content-Type'  => 'application/json',
                ),
                'body'    => wp_json_encode($body),
                'timeout' => 60,
            ));

            if (is_wp_error($response)) {
                wc_add_notice('Payment error: ' . $response->get_error_message(), 'error');
                return;
            }

            $result = json_decode(wp_remote_retrieve_body($response), true);

            if (!empty($result['payment_link'])) {
                return array(
                    'result'   => 'success',
                    'redirect' => $result['payment_link'],
                );
            } else {
                wc_add_notice('Payment error: Unable to create Orchestrate payment.', 'error');
                return;
            }
        }
    }
}

/**
 * Add gateway to WooCommerce
 */
add_filter('woocommerce_payment_gateways', 'orchestrate_add_gateway_class');
function orchestrate_add_gateway_class($methods) {
    $methods[] = 'WC_Gateway_Orchestrate';
    return $methods;
}

/**
 * Register Webhook Endpoint
 */
add_action('rest_api_init', function () {
    register_rest_route('orchestrate/v1', '/webhook', array(
        'methods'  => 'POST',
        'callback' => 'orchestrate_handle_webhook',
        'permission_callback' => '__return_true',
    ));
});

/**
 * Handle Webhook with Retry
 */
function orchestrate_handle_webhook(WP_REST_Request $request) {
    $logger  = wc_get_logger();
    $context = array('source' => 'orchestrate-webhook');
    $body    = $request->get_json_params();

    $logger->info('Webhook received: ' . wp_json_encode($body), $context);

    if (empty($body['order_id']) || empty($body['status'])) {
        $logger->error('Invalid payload received', $context);
        return new WP_REST_Response(['error' => 'Invalid payload'], 400);
    }

    $order_id = intval($body['order_id']);
    $status   = sanitize_text_field($body['status']);
    $order    = wc_get_order($order_id);

    if (!$order) {
        $logger->error('Order not found: ' . $order_id, $context);
        // Schedule retry in 5 minutes
        as_schedule_single_action(
            time() + 300,
            'orchestrate_retry_webhook',
            array('payload' => $body),
            'orchestrate'
        );
        return new WP_REST_Response(['error' => 'Order not found, retry scheduled'], 404);
    }

    try {
        if ($status === 'success') {
            $order->payment_complete();
            $order->add_order_note('Payment confirmed via Orchestrate webhook.');
            $logger->info("Order {$order_id} marked as paid.", $context);
        }

        if ($status === 'failed') {
            $order->update_status('failed', 'Payment failed via Orchestrate webhook.');
            $logger->warning("Order {$order_id} marked as failed.", $context);
        }
    } catch (Exception $e) {
        $logger->error("Error processing webhook for order {$order_id}: " . $e->getMessage(), $context);
        // Retry in 5 mins
        as_schedule_single_action(
            time() + 300,
            'orchestrate_retry_webhook',
            array('payload' => $body),
            'orchestrate'
        );
        return new WP_REST_Response(['error' => 'Processing failed, retry scheduled'], 500);
    }

    return new WP_REST_Response(['message' => 'Webhook handled'], 200);
}

/**
 * Retry Processor
 */
add_action('orchestrate_retry_webhook', 'orchestrate_process_retry');

function orchestrate_process_retry($args) {
    $logger  = wc_get_logger();
    $context = array('source' => 'orchestrate-webhook-retry');

    $body     = $args['payload'];
    $order_id = intval($body['order_id']);
    $status   = sanitize_text_field($body['status']);
    $order    = wc_get_order($order_id);

    if (!$order) {
        $logger->error('Retry failed: Order not found again. Order ID: ' . $order_id, $context);
        return;
    }

    if ($status === 'success') {
        $order->payment_complete();
        $order->add_order_note('Payment confirmed via Orchestrate retry.');
        $logger->info("Retry success: Order {$order_id} marked as paid.", $context);
    }

    if ($status === 'failed') {
        $order->update_status('failed', 'Payment failed via Orchestrate retry.');
        $logger->warning("Retry processed: Order {$order_id} marked as failed.", $context);
    }
}

