<?php

if (!defined('ABSPATH')) exit;

class WC_Gateway_Orchestrate extends WC_Payment_Gateway {

    public function __construct() {
        $this->id                 = 'orchestrate';
        $this->icon               = ''; // add a logo if available
        $this->has_fields         = false;
        $this->method_title       = 'Orchestrate Payments';
        $this->method_description = 'Pay securely via Orchestrate API.';

        $this->init_form_fields();
        $this->init_settings();

        $this->enabled      = $this->get_option('enabled');
        $this->title        = $this->get_option('title');
        $this->description  = $this->get_option('description');
        $this->api_key      = $this->get_option('api_key');
        $this->sandbox_mode = $this->get_option('sandbox_mode') === 'yes';

        add_action('woocommerce_update_options_payment_gateways_' . $this->id,
            array($this, 'process_admin_options'));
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
                'default'     => 'Orchestrate',
            ),
            'description' => array(
                'title'       => 'Description',
                'type'        => 'textarea',
                'default'     => 'Pay via Orchestrate secure checkout.',
            ),
            'api_key' => array(
                'title'       => 'API Key',
                'type'        => 'password',
                'description' => 'Get your API key from the Orchestrate dashboard.'
            ),
            'sandbox_mode' => array(
                'title'   => 'Sandbox Mode',
                'type'    => 'checkbox',
                'label'   => 'Enable Sandbox (Testing)',
                'default' => 'yes'
            )
        );
    }

    public function process_payment($order_id) {
        $order = wc_get_order($order_id);

        $base_url = $this->sandbox_mode
            ? 'https://sandbox.orchestrate.global'
            : 'https://orchestrate.global';

        $endpoint = $base_url . '/api/v1/payments';

        $body = array(
            'amount'      => intval($order->get_total() * 100) / 100, // decimal
            'currency'    => get_woocommerce_currency(),
            'mcc'         => 6012,
            'customer'    => array(
                'name'  => $order->get_billing_first_name() . ' ' . $order->get_billing_last_name(),
                'email' => $order->get_billing_email(),
            ),
            'description' => 'Payment for order #' . $order->get_id(),
            'success_url' => $this->get_return_url($order),
            'cancel_url'  => $order->get_cancel_order_url(),
            'metadata'    => array(
                'order_id' => $order->get_id()
            ),
            'expires_in'  => 3600
        );

        $response = wp_remote_post($endpoint, array(
            'headers' => array(
                'Authorization' => 'Bearer ' . $this->api_key,
                'Content-Type'  => 'application/json'
            ),
            'body'    => json_encode($body)
        ));

        if (is_wp_error($response)) {
            wc_add_notice('Payment error: ' . $response->get_error_message(), 'error');
            return;
        }

        $result = json_decode(wp_remote_retrieve_body($response), true);

        if (!empty($result['payment_link'])) {
            return array(
                'result'   => 'success',
                'redirect' => $result['payment_link']
            );
        } else {
            wc_add_notice('Unable to initiate payment.', 'error');
            return;
        }
    }
}

