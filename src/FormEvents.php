<?php

declare(strict_types=1);

namespace FunnelionWP;

use Funnelion\Cookie\Session;
use Funnelion\FormEvent\Attachment;
use Funnelion\FormEvent\Request as FormEventRequest;
use Funnelion\Http\AfterResponse;
use Throwable;
use WC_Order;
use WPCF7_Submission;

/**
 * Reports conversions to Funnelion. Ships adapters for Contact Form 7 and
 * WooCommerce checkout, plus a generic `funnelion_form_event` action for
 * any other form plugin or custom handler.
 */
final class FormEvents
{
    public function __construct(private readonly Plugin $plugin)
    {
    }

    public function boot(): void
    {
        // Contact Form 7 — fire when a submission passes validation (mail-
        // independent): the lead is captured even if the notification email
        // later bounces or SMTP is down.
        add_action('wpcf7_before_send_mail', [$this, 'contactForm7'], 10, 1);

        // WooCommerce — order successfully placed.
        add_action('woocommerce_checkout_order_processed', [$this, 'wooOrder'], 20, 1);

        // Generic hook: do_action('funnelion_form_event', ['email'=>..., 'phone'=>...]);
        add_action('funnelion_form_event', [$this, 'manual'], 10, 3);
    }

    /** @param mixed $contactForm */
    public function contactForm7($contactForm = null): void
    {
        if (!class_exists(WPCF7_Submission::class)) {
            return;
        }
        $submission = WPCF7_Submission::get_instance();
        if (!$submission) {
            return;
        }
        $posted = $submission->get_posted_data();
        if (!is_array($posted)) {
            return;
        }

        // Funnelion registers the form on its Forms screen by this key
        // and names it after the CF7 title.
        $formKey  = null;
        $formName = null;
        if (is_object($contactForm) && method_exists($contactForm, 'id')) {
            $formKey = 'wp:' . (int) $contactForm->id();
        }
        if (is_object($contactForm) && method_exists($contactForm, 'title')) {
            $formName = (string) $contactForm->title();
        }

        // Files the visitor uploaded. CF7 deletes them as soon as its mail
        // is out, so they are read now; one field can hold several.
        $attachments = [];
        $uploaded    = method_exists($submission, 'uploaded_files') ? $submission->uploaded_files() : [];
        foreach (is_array($uploaded) ? $uploaded : [] as $field => $paths) {
            // CF7 fills a file field's posted value with md5 hashes.
            unset($posted[$field]);
            foreach ((array) $paths as $path) {
                if (is_string($path) && $path !== '') {
                    $attachments[] = Attachment::fromPath($path, (string) $field);
                }
            }
        }

        $this->report($this->mapFields($posted), $formKey, $formName, $attachments);
    }

    /** @param int $orderId */
    public function wooOrder($orderId): void
    {
        if (!function_exists('wc_get_order')) {
            return;
        }
        $order = wc_get_order($orderId);
        if (!$order instanceof WC_Order) {
            return;
        }

        $fields = [
            'email' => $order->get_billing_email(),
            'name'  => trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()),
            'phone' => $order->get_billing_phone(),
        ];

        // One form for every order — the order id is not a form.
        $this->report($fields, 'woocommerce:checkout');
    }

    /**
     * do_action('funnelion_form_event', $fields, $form, $formName).
     *
     * $form names the form so Funnelion can list it on its Forms screen:
     * a string key of your choosing ("quote", "calculator") or a numeric
     * WordPress post id. $formName is its human title. Both optional —
     * without them every submission lands on one "Website form".
     *
     * @param array<string,mixed> $fields
     * @param int|string|null     $form
     * @param string|null         $formName
     */
    public function manual($fields, $form = null, $formName = null): void
    {
        if (!is_array($fields)) {
            return;
        }

        $formKey = null;
        if (is_int($form) || (is_string($form) && ctype_digit($form))) {
            $formKey = 'wp:' . (int) $form;
        } elseif (is_string($form) && trim($form) !== '') {
            $formKey = trim($form);
        }

        $this->report(
            $this->mapFields($fields),
            $formKey,
            is_string($formName) && trim($formName) !== '' ? trim($formName) : null,
        );
    }

    /**
     * Reduce arbitrary posted data to the {email,name,phone} shape
     * Funnelion expects. Overridable wholesale via `funnelion_form_fields`.
     *
     * @param array<string,mixed> $posted
     * @return array<string,string>
     */
    private function mapFields(array $posted): array
    {
        $flat = [];
        foreach ($posted as $key => $value) {
            $k = strtolower((string) $key);
            // Drop Contact Form 7 internals (_wpcf7*) — never useful as lead data.
            if (str_starts_with($k, '_wpcf7')) {
                continue;
            }
            $flat[$k] = is_array($value) ? implode(', ', array_map('strval', $value)) : (string) $value;
        }

        // Track which raw keys were consumed by a canonical field so we don't
        // also pass them through under their raw name.
        $used = [];
        $pick = static function (array $candidates) use ($flat, &$used): string {
            foreach ($candidates as $k) {
                if (!empty($flat[$k])) { $used[] = $k; return $flat[$k]; }
            }
            return '';
        };

        // email: explicit key first, else the first value that validates.
        $email = $pick(['email', 'your-email', 'e-mail', 'el-pastas']);
        if ($email === '') {
            foreach ($flat as $k => $v) {
                if (is_email($v)) { $email = $v; $used[] = $k; break; }
            }
        }

        $name    = $pick(['name', 'your-name', 'fullname', 'vardas']);
        $phone   = $pick(Settings::instance()->phoneFieldNames());
        $message = $pick(['message', 'your-message', 'comment', 'comments', 'zinute', 'žinutė', 'tekstas', 'klausimas']);

        $fields = array_filter([
            'email'   => $email,
            'name'    => $name,
            'phone'   => $phone,
            'message' => $message,
        ], static fn ($v) => $v !== '');

        // Pass through any remaining non-internal fields under their own key
        // (e.g. subject, a custom select) so nothing the visitor entered is lost.
        foreach ($flat as $k => $v) {
            if ($v === '' || in_array($k, $used, true) || isset($fields[$k])) {
                continue;
            }
            if (str_contains($k, 'honeypot')) {
                continue;
            }
            $fields[$k] = $v;
        }

        /** @var array<string,string> $fields */
        $fields = apply_filters('funnelion_form_fields', $fields, $posted);
        return $fields;
    }

    /**
     * @param array<string,string> $fields
     * @param list<Attachment>     $attachments
     */
    private function report(array $fields, ?string $formKey, ?string $formName = null, array $attachments = []): void
    {
        if ($fields === []) {
            Support::log('form event skipped: no recognisable fields');
            return;
        }

        $client = $this->plugin->client();
        if ($client === null) {
            return;
        }

        $settings = Settings::instance();

        // CF7 and admin-ajax handlers run on a REST / AJAX URL; the page
        // the visitor submitted from is the referrer.
        $behindApi = wp_doing_ajax() || (defined('REST_REQUEST') && REST_REQUEST);

        try {
            $request = new FormEventRequest(
                ip:          Support::clientIp(),
                fields:      $fields,
                url:         $behindApi ? (Support::referrer() ?? Support::currentUrl()) : Support::currentUrl(),
                referrer:    Support::referrer(),
                userAgent:   Support::userAgent(),
                visitorId:   Session::readFromGlobals(),
                formKey:     $formKey,
                formName:    $formName,
                language:    Support::language(),
                gaClientId:  Support::gaClientId(),
                gaSessionId: Support::gaSessionId($settings->gaMeasurementId()),
                attachments: $attachments,
            );
        } catch (Throwable $e) {
            Support::log('form event threw: ' . $e->getMessage());
            return;
        }

        $send = static function () use ($client, $request): void {
            try {
                $response = $client->formEventOrNull($request);
                if ($response !== null) {
                    Support::log('form event: status=' . $response->status . ' attribution=' . (string) $response->attributionStatus);
                } else {
                    Support::log('form event returned null (fail-open)');
                }
            } catch (Throwable $e) {
                Support::log('form event threw: ' . $e->getMessage());
            }
        };

        // Uploading files takes seconds: send them after the visitor has
        // the form's answer, so the form never waits on Funnelion.
        if ($request->carriesFiles()) {
            AfterResponse::defer($send);
            return;
        }

        $send();
    }
}
