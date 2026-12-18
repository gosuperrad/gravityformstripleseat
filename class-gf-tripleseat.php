<?php

/**
 * Gravity Forms Tripleseat Feed Add-On.
 *
 * Sends Gravity Forms submissions to the Tripleseat Lead API. Each form can have one or
 * more feeds; every feed maps form fields to Tripleseat lead fields (including the
 * campaign_* / gclid UTM fields) and targets a Tripleseat lead form by ID. The account
 * public key is stored once in the add-on's global settings.
 *
 * @link https://support.tripleseat.com/hc/en-us/articles/205161948-Lead-Form-API-endpoint
 *
 * @package GF_Tripleseat
 */

if (! defined('ABSPATH')) {
    exit;
}

GFForms::include_feed_addon_framework();

class GF_Tripleseat extends GFFeedAddOn
{
    /**
     * Default Tripleseat Lead API endpoint (JSONP). Overridable in settings.
     */
    public const DEFAULT_API_BASE = 'https://api.tripleseat.com/v1/leads/create.js';

    protected $_version                  = GF_TRIPLESEAT_VERSION;
    protected $_min_gravityforms_version = '2.4';
    protected $_slug                     = 'gravityformstripleseat';
    protected $_path                     = 'gravityformstripleseat/gravityformstripleseat.php';
    protected $_full_path                = __FILE__;
    protected $_title                    = 'Gravity Forms Tripleseat Add-On';
    protected $_short_title              = 'Tripleseat';

    private static $_instance = null;

    /**
     * Get an instance of this class.
     *
     * @return GF_Tripleseat
     */
    public static function get_instance()
    {
        if (self::$_instance === null) {
            self::$_instance = new self();
        }

        return self::$_instance;
    }

    // # FEED PROCESSING -------------------------------------------------------------------------------------------------

    /**
     * Build the Tripleseat lead payload from the mapped fields and POST it to the API.
     *
     * @param array $feed  The feed object being processed.
     * @param array $entry The entry object being processed.
     * @param array $form  The form object being processed.
     *
     * @return array|void The entry, unchanged.
     */
    public function process_feed($feed, $entry, $form)
    {
        $public_key   = trim((string) $this->get_plugin_setting('public_key'));
        $api_base     = $this->get_api_base();
        $lead_form_id = trim((string) rgars($feed, 'meta/lead_form_id'));

        if ($public_key === '' || $lead_form_id === '') {
            $this->fail_feed(esc_html__('Tripleseat public key or lead form ID is missing; lead not sent.', 'gravityformstripleseat'), $feed, $entry, $form);

            return $entry;
        }

        $body = array_merge(
            $this->map_lead_values($feed, 'leadFields', $form, $entry),
            $this->map_lead_values($feed, 'campaignFields', $form, $entry),
            $this->map_custom_field_values($feed, $form, $entry),
        );

        $extra_info = $this->build_extra_information($feed, $form, $entry);

        if ($extra_info !== '') {
            $existing                             = (string) ($body['lead[additional_information]'] ?? '');
            $body['lead[additional_information]'] = $existing === '' ? $extra_info : $existing . "\n\n" . $extra_info;
        }

        if (empty($body['lead[email_address]'])) {
            $this->fail_feed(esc_html__('Email address is empty; Tripleseat lead not sent.', 'gravityformstripleseat'), $feed, $entry, $form);

            return $entry;
        }

        $url = add_query_arg(
            [
                'lead_form_id' => rawurlencode($lead_form_id),
                'public_key'   => rawurlencode($public_key),
            ],
            $api_base,
        );

        $this->log_debug(__METHOD__ . '(): Sending lead to Tripleseat => ' . print_r($body, true));

        $response = wp_safe_remote_post(
            $url,
            [
                'body'    => $body,
                'timeout' => 30,
            ],
        );

        if (is_wp_error($response)) {
            $this->fail_feed(sprintf(esc_html__('Tripleseat request failed: %s', 'gravityformstripleseat'), $response->get_error_message()), $feed, $entry, $form);
            $this->log_error(__METHOD__ . '(): Request failed => ' . $response->get_error_message());

            return $entry;
        }

        $code      = wp_remote_retrieve_response_code($response);
        $resp_body = wp_remote_retrieve_body($response);
        $this->log_debug(__METHOD__ . "(): Tripleseat responded [{$code}] => " . print_r($resp_body, true));

        if ($code < 200 || $code >= 300) {
            $this->fail_feed(sprintf(esc_html__('Tripleseat returned HTTP %s.', 'gravityformstripleseat'), $code), $feed, $entry, $form);

            return $entry;
        }

        // Tripleseat's Lead API answers HTTP 200 even when it rejects the lead, reporting the
        // reason in the body (e.g. {"errors":{"Event Date":["can't be blank"]}}). Without this
        // check a rejected lead looks like a success: no entry note, nothing created in Tripleseat.
        $parsed = json_decode($resp_body, true);

        if (is_array($parsed) && ! empty($parsed['errors'])) {
            $messages = $this->flatten_tripleseat_errors($parsed['errors']);
            $this->fail_feed(sprintf(esc_html__('Tripleseat rejected the lead: %s', 'gravityformstripleseat'), $messages), $feed, $entry, $form);
            $this->log_error(__METHOD__ . '(): Tripleseat rejected the lead => ' . $messages);
        }

        return $entry;
    }

    /**
     * Record a feed error and notify the configured recipients that a lead was lost.
     *
     * Wraps add_feed_error() so every path that prevents a submission from reaching
     * Tripleseat both marks the entry (as before) and actively alerts someone.
     *
     * @param string $message The failure reason shown on the entry and in the alert.
     * @param array  $feed    The feed being processed.
     * @param array  $entry   The entry being processed.
     * @param array  $form    The form being processed.
     *
     * @return void
     */
    private function fail_feed($message, $feed, $entry, $form)
    {
        $this->add_feed_error($message, $feed, $entry, $form);
        $this->send_failure_notification($message, $feed, $entry, $form);
    }

    /**
     * Email the configured recipients when a submission fails to reach Tripleseat.
     *
     * No-op when there is no recipient (blank setting and no site admin email). A
     * failed send is logged but never interrupts feed processing.
     *
     * @param string $reason The human-readable failure reason.
     * @param array  $feed   The feed being processed.
     * @param array  $entry  The entry being processed.
     * @param array  $form   The form being processed.
     *
     * @return void
     */
    private function send_failure_notification($reason, $feed, $entry, $form)
    {
        $recipients = $this->get_notification_recipients();

        if (empty($recipients)) {
            return;
        }

        $form_title = (string) rgar($form, 'title');
        $feed_name  = (string) rgars($feed, 'meta/feedName');
        $entry_id   = (string) rgar($entry, 'id');
        $entry_url  = admin_url(
            sprintf('admin.php?page=gf_entries&view=entry&id=%d&lid=%d', (int) rgar($form, 'id'), (int) $entry_id),
        );

        // The reason arrives HTML-escaped (it doubles as the admin feed-error note);
        // decode it so entities like &#039; don't leak into the plain-text email.
        $reason = wp_specialchars_decode($reason, ENT_QUOTES);

        $subject = sprintf(
            /* translators: %s: form title. */
            __('[%s] A Tripleseat lead was not submitted', 'gravityformstripleseat'),
            $form_title,
        );

        $lines = [
            __('A Gravity Forms submission failed to reach Tripleseat and may need manual follow-up.', 'gravityformstripleseat'),
            '',
            sprintf(__('Reason: %s', 'gravityformstripleseat'), $reason),
            sprintf(__('Form: %s', 'gravityformstripleseat'), $form_title),
            sprintf(__('Feed: %s', 'gravityformstripleseat'), $feed_name),
            sprintf(__('Entry: #%s', 'gravityformstripleseat'), $entry_id),
            '',
            __('View the entry:', 'gravityformstripleseat'),
            $entry_url,
        ];

        $sent = wp_mail($recipients, $subject, implode("\n", $lines));

        if (! $sent) {
            $this->log_error(__METHOD__ . '(): Failed to send Tripleseat failure notification for entry #' . $entry_id);
        }
    }

    /**
     * Resolve the failure-notification recipients from the add-on settings.
     *
     * Accepts a comma/semicolon/whitespace-separated list; falls back to the site
     * admin email when blank. Invalid addresses are dropped.
     *
     * @return array
     */
    private function get_notification_recipients()
    {
        $configured = trim((string) $this->get_plugin_setting('notification_email'));

        if ($configured === '') {
            $admin = sanitize_email((string) get_option('admin_email'));

            return is_email($admin) ? [$admin] : [];
        }

        $candidates = preg_split('/[,;\s]+/', $configured, -1, PREG_SPLIT_NO_EMPTY);
        $recipients = array_filter(array_map('sanitize_email', $candidates), 'is_email');

        return array_values(array_unique($recipients));
    }

    /**
     * Flatten Tripleseat's { field: [messages] } error object into a readable one-line string.
     *
     * @param array $errors The decoded "errors" payload from a Tripleseat response.
     *
     * @return string
     */
    private function flatten_tripleseat_errors($errors)
    {
        $parts = [];

        foreach ((array) $errors as $field => $messages) {
            $messages = is_array($messages) ? implode(', ', $messages) : (string) $messages;
            $parts[]  = (is_string($field) && $field !== '') ? "{$field}: {$messages}" : $messages;
        }

        return implode('; ', $parts);
    }

    /**
     * Map a feed's field_map values into Tripleseat lead[...] body keys, skipping empties.
     *
     * @param array  $feed       The feed object.
     * @param string $field_name The field_map setting name (leadFields|campaignFields).
     * @param array  $form       The form object.
     * @param array  $entry      The entry object.
     *
     * @return array
     */
    private function map_lead_values($feed, $field_name, $form, $entry)
    {
        $mapped = $this->get_field_map_fields($feed, $field_name);
        $values = [];

        foreach ($mapped as $key => $field_id) {
            if (rgblank($field_id)) {
                continue;
            }

            $value = $this->get_field_value($form, $entry, $field_id);

            if ($value !== '' && $value !== null) {
                $values["lead[{$key}]"] = $value;
            }
        }

        return $values;
    }

    /**
     * Map the feed's custom field rows into Tripleseat's nested custom field attributes.
     *
     * Each row pairs a Tripleseat custom field ID with a form field. Tripleseat expects
     * lead[custom_field_values_attributes][n][custom_field_id] and [value]; rows with a
     * non-numeric ID or an empty value are skipped. For a drop-down custom field the
     * value must match one of Tripleseat's options exactly.
     *
     * @param array $feed  The feed object.
     * @param array $form  The form object.
     * @param array $entry The entry object.
     *
     * @return array
     */
    private function map_custom_field_values($feed, $form, $entry)
    {
        $values = [];
        $index  = 0;

        foreach ($this->get_generic_map_fields($feed, 'customFields') as $custom_field_id => $field_id) {
            $custom_field_id = trim((string) $custom_field_id);

            if (rgblank($field_id) || ! ctype_digit($custom_field_id)) {
                continue;
            }

            $value = trim((string) $this->get_field_value($form, $entry, $field_id));

            if ($value === '') {
                continue;
            }

            $values["lead[custom_field_values_attributes][{$index}][custom_field_id]"] = $custom_field_id;
            $values["lead[custom_field_values_attributes][{$index}][value]"]           = $value;
            $index++;
        }

        return $values;
    }

    /**
     * Build "Label: value" lines for the feed's extra information rows.
     *
     * Lets a form send answers Tripleseat has no lead field for (e.g. "How did you
     * hear about us?") by appending them to Additional Information. Empty answers are
     * left out.
     *
     * @param array $feed  The feed object.
     * @param array $form  The form object.
     * @param array $entry The entry object.
     *
     * @return string
     */
    private function build_extra_information($feed, $form, $entry)
    {
        $lines = [];

        foreach ($this->get_generic_map_fields($feed, 'extraInformation') as $label => $field_id) {
            if (rgblank($field_id)) {
                continue;
            }

            $value = trim((string) $this->get_field_value($form, $entry, $field_id));

            if ($value === '') {
                continue;
            }

            $label   = trim((string) $label);
            $lines[] = $label === '' ? $value : "{$label}: {$value}";
        }

        return implode("\n", $lines);
    }

    /**
     * Resolve the API endpoint, enforcing HTTPS so lead PII is never sent in cleartext.
     *
     * Falls back to the default endpoint if the configured value is empty or not HTTPS.
     *
     * @return string
     */
    private function get_api_base()
    {
        $api_base = esc_url_raw(trim((string) $this->get_plugin_setting('api_base')));

        if ($api_base === '' || stripos($api_base, 'https://') !== 0) {
            return self::DEFAULT_API_BASE;
        }

        return $api_base;
    }

    // # ADMIN -----------------------------------------------------------------------------------------------------------

    /**
     * Global add-on settings (Forms → Settings → Tripleseat).
     *
     * @return array
     */
    public function plugin_settings_fields()
    {
        return [
            [
                'title'       => esc_html__('Tripleseat Account', 'gravityformstripleseat'),
                'description' => esc_html__('Enter the public key for your Tripleseat account. You can find it alongside the lead form embed code in Tripleseat under Settings → Lead Forms.', 'gravityformstripleseat'),
                'fields'      => [
                    [
                        'name'       => 'public_key',
                        'label'      => esc_html__('Public Key', 'gravityformstripleseat'),
                        'type'       => 'text',
                        'class'      => 'medium',
                        'input_type' => 'password',
                        'tooltip'    => '<h6>' . esc_html__('Public Key', 'gravityformstripleseat') . '</h6>' . esc_html__('The account-level public key used to authenticate Lead API requests.', 'gravityformstripleseat'),
                    ],
                    [
                        'name'          => 'api_base',
                        'label'         => esc_html__('API Endpoint', 'gravityformstripleseat'),
                        'type'          => 'text',
                        'class'         => 'large',
                        'default_value' => self::DEFAULT_API_BASE,
                        'tooltip'       => '<h6>' . esc_html__('API Endpoint', 'gravityformstripleseat') . '</h6>' . esc_html__('Leave as the default unless Tripleseat instructs otherwise.', 'gravityformstripleseat'),
                    ],
                ],
            ],
            [
                'title'       => esc_html__('Failure Notifications', 'gravityformstripleseat'),
                'description' => esc_html__('Get emailed when a submission cannot be sent to Tripleseat — for example when Tripleseat rejects the lead, the request fails, or a required field is missing — so a lost lead can be followed up manually.', 'gravityformstripleseat'),
                'fields'      => [
                    [
                        'name'    => 'notification_email',
                        'label'   => esc_html__('Notification Email(s)', 'gravityformstripleseat'),
                        'type'    => 'text',
                        'class'   => 'large',
                        'tooltip' => '<h6>' . esc_html__('Notification Email(s)', 'gravityformstripleseat') . '</h6>' . esc_html__('Where to send alerts about leads that failed to reach Tripleseat. Separate multiple addresses with commas. Leave blank to notify the site admin email.', 'gravityformstripleseat'),
                    ],
                ],
            ],
        ];
    }

    /**
     * Per-feed settings (Form Settings → Tripleseat).
     *
     * @return array
     */
    public function feed_settings_fields()
    {
        return [
            [
                'title'  => esc_html__('Tripleseat Feed Settings', 'gravityformstripleseat'),
                'fields' => [
                    [
                        'name'    => 'feedName',
                        'label'   => esc_html__('Feed Name', 'gravityformstripleseat'),
                        'type'    => 'text',
                        'class'   => 'medium',
                        'tooltip' => '<h6>' . esc_html__('Feed Name', 'gravityformstripleseat') . '</h6>' . esc_html__('Enter a name to uniquely identify this feed.', 'gravityformstripleseat'),
                    ],
                    [
                        'name'     => 'lead_form_id',
                        'label'    => esc_html__('Lead Form ID', 'gravityformstripleseat'),
                        'type'     => 'text',
                        'class'    => 'small',
                        'required' => true,
                        'tooltip'  => '<h6>' . esc_html__('Lead Form ID', 'gravityformstripleseat') . '</h6>' . esc_html__('The numeric ID of the Tripleseat lead form that should receive these submissions.', 'gravityformstripleseat'),
                    ],
                ],
            ],
            [
                'title'       => esc_html__('Lead Fields', 'gravityformstripleseat'),
                'description' => esc_html__('Map your form fields to Tripleseat lead fields.', 'gravityformstripleseat'),
                'fields'      => [
                    [
                        'name'      => 'leadFields',
                        'type'      => 'field_map',
                        'field_map' => $this->lead_field_map(),
                    ],
                ],
            ],
            [
                'title'       => esc_html__('Custom Fields', 'gravityformstripleseat'),
                'description' => esc_html__('Send form fields to Tripleseat custom fields. Add a row per custom field: enter the Tripleseat custom field ID as the key and pick the form field that holds its value. For a drop-down custom field, the form field\'s values must match Tripleseat\'s options exactly.', 'gravityformstripleseat'),
                'fields'      => [
                    [
                        'name'        => 'customFields',
                        'type'        => 'generic_map',
                        'key_field'   => [
                            'title'        => esc_html__('Tripleseat Custom Field ID', 'gravityformstripleseat'),
                            'allow_custom' => true,
                            'choices'      => [],
                        ],
                        'value_field' => [
                            'title'        => esc_html__('Form Field', 'gravityformstripleseat'),
                            'allow_custom' => false,
                        ],
                    ],
                ],
            ],
            [
                'title'       => esc_html__('Extra Information', 'gravityformstripleseat'),
                'description' => esc_html__('Append answers that have no Tripleseat lead field, such as "How did you hear about us?", to Additional Information. Each row adds a "Label: answer" line; empty answers are skipped.', 'gravityformstripleseat'),
                'fields'      => [
                    [
                        'name'        => 'extraInformation',
                        'type'        => 'generic_map',
                        'key_field'   => [
                            'title'        => esc_html__('Label', 'gravityformstripleseat'),
                            'allow_custom' => true,
                            'choices'      => [],
                        ],
                        'value_field' => [
                            'title'        => esc_html__('Form Field', 'gravityformstripleseat'),
                            'allow_custom' => false,
                        ],
                    ],
                ],
            ],
            [
                'title'       => esc_html__('Campaign / UTM Fields', 'gravityformstripleseat'),
                'description' => esc_html__('Map hidden form fields holding UTM / GCLID values to Tripleseat campaign fields. Use hidden fields with "Allow field to be populated dynamically" set to utm_source, utm_medium, utm_campaign, utm_term, utm_content and gclid.', 'gravityformstripleseat'),
                'fields'      => [
                    [
                        'name'      => 'campaignFields',
                        'type'      => 'field_map',
                        'field_map' => $this->campaign_field_map(),
                    ],
                ],
            ],
            [
                'title'  => esc_html__('Condition', 'gravityformstripleseat'),
                'fields' => [
                    [
                        'name'           => 'condition',
                        'type'           => 'feed_condition',
                        'checkbox_label' => esc_html__('Enable Condition', 'gravityformstripleseat'),
                        'instructions'   => esc_html__('Send to Tripleseat if', 'gravityformstripleseat'),
                    ],
                ],
            ],
        ];
    }

    /**
     * Tripleseat lead field map definition.
     *
     * @return array
     */
    private function lead_field_map()
    {
        return [
            ['name' => 'first_name', 'label' => esc_html__('First Name', 'gravityformstripleseat'), 'required' => false],
            ['name' => 'last_name', 'label' => esc_html__('Last Name', 'gravityformstripleseat'), 'required' => false],
            ['name' => 'email_address', 'label' => esc_html__('Email Address', 'gravityformstripleseat'), 'required' => true, 'field_type' => ['email', 'hidden']],
            ['name' => 'phone_number', 'label' => esc_html__('Phone Number', 'gravityformstripleseat'), 'required' => false],
            ['name' => 'company', 'label' => esc_html__('Company', 'gravityformstripleseat'), 'required' => false],
            ['name' => 'event_description', 'label' => esc_html__('Event Description', 'gravityformstripleseat'), 'required' => false],
            ['name' => 'event_date', 'label' => esc_html__('Event Date', 'gravityformstripleseat'), 'required' => false],
            ['name' => 'start_time', 'label' => esc_html__('Start Time', 'gravityformstripleseat'), 'required' => false],
            ['name' => 'end_time', 'label' => esc_html__('End Time', 'gravityformstripleseat'), 'required' => false],
            ['name' => 'guest_count', 'label' => esc_html__('Guest Count', 'gravityformstripleseat'), 'required' => false],
            ['name' => 'location_id', 'label' => esc_html__('Location ID', 'gravityformstripleseat'), 'required' => false],
            ['name' => 'additional_information', 'label' => esc_html__('Additional Information', 'gravityformstripleseat'), 'required' => false],
        ];
    }

    /**
     * Tripleseat campaign / UTM field map definition.
     *
     * @return array
     */
    private function campaign_field_map()
    {
        $fields = [
            'campaign_source'  => esc_html__('Campaign Source (utm_source)', 'gravityformstripleseat'),
            'campaign_medium'  => esc_html__('Campaign Medium (utm_medium)', 'gravityformstripleseat'),
            'campaign_name'    => esc_html__('Campaign Name (utm_campaign)', 'gravityformstripleseat'),
            'campaign_term'    => esc_html__('Campaign Term (utm_term)', 'gravityformstripleseat'),
            'campaign_content' => esc_html__('Campaign Content (utm_content)', 'gravityformstripleseat'),
            'gclid'            => esc_html__('Google Click ID (gclid)', 'gravityformstripleseat'),
        ];

        $map = [];
        foreach ($fields as $name => $label) {
            $map[] = [
                'name'       => $name,
                'label'      => $label,
                'required'   => false,
                'field_type' => ['hidden', 'text'],
            ];
        }

        return $map;
    }

    /**
     * Columns shown on the feed list page.
     *
     * @return array
     */
    public function feed_list_columns()
    {
        return [
            'feedName'     => esc_html__('Feed Name', 'gravityformstripleseat'),
            'lead_form_id' => esc_html__('Lead Form ID', 'gravityformstripleseat'),
        ];
    }

    /**
     * Block feed creation until the account public key is configured.
     *
     * @return bool
     */
    public function can_create_feed()
    {
        return trim((string) $this->get_plugin_setting('public_key')) !== '';
    }

    /**
     * Allow feeds to be duplicated from the feed list.
     *
     * @param int|array $id The feed ID, or the feed object when duplicating a form.
     *
     * @return bool
     */
    public function can_duplicate_feed($id)
    {
        return true;
    }

    /**
     * Guidance shown on the feed list when the add-on isn't configured.
     *
     * @return string
     */
    public function feed_list_message()
    {
        if ($this->can_create_feed()) {
            return parent::feed_list_message();
        }

        $settings_label = sprintf(esc_html__('%s Settings', 'gravityformstripleseat'), $this->get_short_title());
        $settings_link  = sprintf('<a href="%s">%s</a>', esc_url($this->get_plugin_settings_url()), $settings_label);

        return sprintf(esc_html__('To get started, configure your Tripleseat public key on the %s page.', 'gravityformstripleseat'), $settings_link);
    }

    /**
     * Plugin/form settings menu icon.
     *
     * @return string
     */
    public function get_menu_icon()
    {
        return file_get_contents($this->get_base_path() . '/assets/images/tripleseat.svg');
    }
}
