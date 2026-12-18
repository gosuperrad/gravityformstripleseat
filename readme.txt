=== Gravity Forms Tripleseat Add-On ===
Contributors: superrad
Tags: gravity forms, tripleseat, leads, crm, utm
Requires at least: 6.0
Tested up to: 6.8
Requires PHP: 8.0
Stable tag: 1.3.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Send Gravity Forms submissions to the Tripleseat Lead API, with per-form field mapping
and built-in UTM / GCLID campaign tracking.

== Description ==

This add-on connects Gravity Forms to Tripleseat using the Tripleseat Lead Form API. It
is built on the Gravity Forms Feed Add-On Framework, so it behaves like the other feed
add-ons you already know: configure the account once, then add a feed per form.

Features:

* Account public key stored once in the global add-on settings.
* One or more feeds per form, each targeting a specific Tripleseat lead form by ID.
* Field mapping for the standard Tripleseat lead fields (name, email, phone, company,
  event description, event date, start/end time, guest count, location ID, additional
  information).
* First-class UTM / GCLID capture: the add-on persists utm_source, utm_medium,
  utm_campaign, utm_term, utm_content and gclid across page views and feeds them into
  Tripleseat's campaign_source, campaign_medium, campaign_name, campaign_term,
  campaign_content and gclid lead fields.
* Feed conditions, feed duplication, and full debug logging via Gravity Forms.
* Email notifications when a submission can't be sent to Tripleseat (rejection,
  request failure, or missing configuration), so a lost lead can be followed up.
* Optional future-only date restriction: add the `gf-future-date` CSS class to any Date
  field to block past dates (client + server side), using Gravity Forms' native
  datepicker filter — no CDN assets or hardcoded field IDs.

== Installation ==

= Via Composer =

This plugin is distributed through its GitHub repository rather than Packagist. Add the
VCS repository to your project's `composer.json`:

    "repositories": [
        { "type": "vcs", "url": "https://github.com/gosuperrad/gravityformstripleseat" }
    ]

Then require it:

    composer require superrad/gravityformstripleseat:^1.0

`composer/installers` places the plugin in the correct directory automatically — on
Bedrock installs that is `web/app/plugins/gravityformstripleseat/`, otherwise
`wp-content/plugins/gravityformstripleseat/`. To track the main development branch
instead of stable releases, require `dev-main` rather than `^1.0`. The repository is
public, so no authentication is required.

= Manual =

1. Install and activate Gravity Forms (2.4+).
2. Install and activate this add-on.
3. Go to Forms → Settings → Tripleseat and enter your Tripleseat **public key** (found
   next to the lead form embed code in Tripleseat under Settings → Lead Forms).
4. Edit a form, open Settings → Tripleseat, and add a feed:
   * Enter the **Lead Form ID** of the Tripleseat lead form to receive submissions.
   * Map your form fields to the Tripleseat lead fields.

For a full walkthrough — including the location selector and UTM/GCLID setup — see
`docs/form-setup.md`.

== Capturing UTM / GCLID campaign data ==

The add-on automatically reads `utm_source`, `utm_medium`, `utm_campaign`, `utm_term`,
`utm_content` and `gclid` from the page URL and stores them in a first-party cookie
(last-touch, 30 days), so the values survive even if the visitor browses several pages
before reaching the form.

To pass them to Tripleseat:

1. Add six **Hidden** fields to your form.
2. For each, enable **Allow field to be populated dynamically** and set the parameter
   name to one of: `utm_source`, `utm_medium`, `utm_campaign`, `utm_term`,
   `utm_content`, `gclid`.
3. In the form's Tripleseat feed, under **Campaign / UTM Fields**, map each hidden field
   to its matching Tripleseat campaign field.

On submission the campaign values appear on the Tripleseat Lead Details page and in
reporting. Empty values are omitted from the request.

== Changelog ==

= 1.3.0 =
* Add Tripleseat custom fields. A new Custom Fields section on the feed maps a
  Tripleseat custom field ID to a form field and sends it as
  lead[custom_field_values_attributes]. For a drop-down custom field the form
  values must match Tripleseat's options exactly.
* Add Extra Information. Answers with no Tripleseat lead field (such as "How did
  you hear about us?") can be appended to Additional Information as
  "Label: answer" lines. Empty answers are skipped.

= 1.2.0 =
* Add failure notifications. When a submission can't be delivered to Tripleseat —
  Tripleseat rejects the lead, the request fails, a non-2xx response comes back, or
  the account/feed is misconfigured — the add-on now emails a configurable recipient
  (defaulting to the site admin) with the reason and a link to the entry, in addition
  to the existing feed error on the entry. Set the recipient under Forms → Settings →
  Tripleseat → Failure Notifications.

= 1.1.0 =
* Detect Tripleseat lead rejections. The Lead API returns HTTP 200 even when it
  rejects a lead (reporting the reason in the response body, e.g. a required field
  left blank). The add-on now parses the body and records a feed error on the entry
  and in the log instead of treating the rejection as a success.

= 1.0.0 =
* Initial release.
