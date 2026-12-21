<?php

namespace Genero\GravityFormsAltcha;

class Integration
{
    public const POST_FIELD = 'altcha';

    public const SCRIPT_HANDLE = 'gravityforms-altcha-widget';

    /**
     * A valid, correctly solved payload that had already been accepted once.
     * Lives here rather than on {@see Challenge} because replay is enforced by
     * this class, not by the verification itself.
     */
    public const REASON_REPLAY = 'replay';

    /**
     * How long an accepted proof is remembered. Well past its expiry, so a
     * browser that re-sends an accepted submission hours later (an in-app
     * browser restoring a tab) is told apart from a visitor whose proof ran
     * out before they got through.
     */
    public const SEEN_FOR = 7 * DAY_IN_SECONDS;

    /**
     * Form ids this request rejected, so the validation banner is only replaced
     * for our own rejections and never for ordinary field errors.
     *
     * Validation and the re-render of the form happen within the same request
     * for both standard and AJAX submissions, so per-instance state suffices.
     *
     * @var array<int, true>
     */
    private array $rejected = [];

    public static function register(): void
    {
        $instance = new self;
        add_filter('gform_submit_button', [$instance, 'injectWidget'], 10, 2);
        add_filter('gform_validation', [$instance, 'validate']);
        add_filter('gform_validation_message', [$instance, 'validationMessage'], 10, 2);
        add_action('gform_enqueue_scripts', [$instance, 'enqueueScripts'], 10, 2);
    }

    /**
     * Renders the ALTCHA web component right above the submit button.
     * `auto=onload` kicks off the proof-of-work the moment the form is rendered
     * so it's almost always done by the time a human finishes typing.
     * `display=invisible` (widget v3) renders zero UI — only a hidden `altcha`
     * input remains in the DOM, which Gravity Forms posts back like any other
     * field. `hidefooter` is a defensive belt-and-braces in case the widget
     * ever falls back to a visible mode.
     *
     * @param  array<string, mixed>  $form
     */
    public function injectWidget(string $buttonInput, array $form): string
    {
        if (! $this->shouldProtect($form)) {
            return $buttonInput;
        }

        $formId = isset($form['id']) ? (int) $form['id'] : null;
        $endpoint = esc_url(ChallengeEndpoint::url($formId ?: null));
        $widget = sprintf(
            '<altcha-widget challenge="%s" auto="onload" display="invisible" hidefooter></altcha-widget>',
            $endpoint
        );

        return $widget.$buttonInput;
    }

    /**
     * Rejects the submission when the proof is missing, malformed, or doesn't
     * verify.
     *
     * There's no visible field to hang the error on, so the message is surfaced
     * by replacing the form-level validation banner — see
     * {@see self::validationMessage()}. We only note the form id here; the
     * banner is rendered later in the same request.
     *
     * @param  array{is_valid: bool, form: array<string, mixed>}  $result
     * @return array{is_valid: bool, form: array<string, mixed>}
     */
    public function validate(array $result): array
    {
        if (! $this->shouldProtect($result['form'])) {
            return $result;
        }

        $formId = $result['form']['id'] ?? null;

        $payload = isset($_POST[self::POST_FIELD]) && is_string($_POST[self::POST_FIELD])
            ? sanitize_text_field(wp_unslash($_POST[self::POST_FIELD]))
            : '';

        $challenge = $this->challenge();
        $reason = $challenge->classify($payload, ChallengeEndpoint::costFor(is_numeric($formId) ? (int) $formId : null));

        if ($reason === Challenge::REASON_OK) {
            if (! $this->isReplay($payload)) {
                Logger::record('altcha', 'pass', ['form' => $formId]);

                return $result;
            }
            $reason = self::REASON_REPLAY;
        } elseif ($reason === Challenge::REASON_EXPIRED && $this->wasAccepted($payload)) {
            // An accepted submission sent again after its proof expired: its
            // entry exists, so nobody was turned away.
            $reason = self::REASON_REPLAY;
        }

        $context = $this->failureContext($formId, $reason, $payload, $challenge);
        Logger::record('altcha', 'fail', $context);
        $this->reportToMonitoring($context, $payload);

        $result['is_valid'] = false;
        $this->rejected[(int) $formId] = true;

        return $result;
    }

    /**
     * Replaces Gravity Forms' generic validation banner when *we* rejected the
     * submission.
     *
     * GF's default banner reads "There was a problem with your submission.
     * Please review the fields below." Because an ALTCHA rejection highlights
     * no field, that instruction sends people hunting for a broken field that
     * doesn't exist — which is exactly how this was once misdiagnosed as a
     * form-configuration bug. Our message names the actual recovery action:
     * reload and try again.
     *
     * Only fires for forms we rejected, so genuine field errors keep GF's
     * wording.
     *
     * The markup mirrors `GFFormDisplay::get_validation_errors_markup()`,
     * including how it derives the `hide_summary` class from the form's own
     * `validationSummary` setting — hardcoding that class would override an
     * admin's choice, and GF appends its (here empty) error list based on the
     * same setting.
     *
     * @param  string  $message  the markup GF built
     * @param  array<string, mixed>  $form
     */
    public function validationMessage(string $message, array $form): string
    {
        $formId = isset($form['id']) ? (int) $form['id'] : 0;

        if (! isset($this->rejected[$formId])) {
            return $message;
        }

        $hideSummary = empty($form['validationSummary']) ? ' hide_summary' : '';

        return sprintf(
            '<h2 class="gform_submission_error%s"><span class="gform-icon gform-icon--circle-error"></span>%s</h2>',
            $hideSummary,
            esc_html($this->errorMessage())
        );
    }

    /**
     * Builds the non-PII context recorded alongside a rejection.
     *
     * `reason` alone answers most questions, but not the one that matters most
     * for an expired challenge: was the visitor a few seconds over, or half an
     * hour? `expired_for` (seconds past `expiresAt`) turns "expiry is hurting
     * us" from a hunch into a number, and shows whether the widget's renewal is
     * doing its job in the field.
     *
     * @return array<string, mixed>
     */
    private function failureContext(mixed $formId, string $reason, string $payload, Challenge $challenge): array
    {
        $context = ['form' => $formId, 'reason' => $reason];

        if ($reason !== Challenge::REASON_EXPIRED) {
            return $context;
        }

        $fingerprint = $challenge->fingerprint($payload);
        if ($fingerprint === null || $fingerprint['expiresAt'] === null) {
            return $context;
        }

        $context['expired_for'] = max(0, time() - $fingerprint['expiresAt']);

        return $context;
    }

    /**
     * Tells gds-monitoring (when installed) about rejections that may be real
     * people turned away, since nothing is saved for a refused submission. A
     * missing, malformed or replayed proof is what bots send, so it isn't
     * reported.
     *
     * - Expired: a challenge we signed ran out before the visitor submitted.
     *   Each is a person, so it isn't throttled, but only its first rejection
     *   is one: the same payload posted again is not another person.
     * - Invalid signature: the HMAC key changed under an open page. Anyone
     *   can post a forged signature at will, and a key change comes as a
     *   burst, so this one is throttled, under its own key (gds-monitoring's
     *   third argument: a throttle key, '' for the source, false for none).
     *
     * @param  array<string, mixed>  $context
     */
    private function reportToMonitoring(array $context, string $payload): void
    {
        $reason = (string) $context['reason'];
        $message = sprintf('rejected form %d (%s)', (int) $context['form'], $reason);

        if ($reason === Challenge::REASON_INVALID_SIGNATURE) {
            do_action('gds/monitoring/report', 'altcha', $message, 'altcha-invalid-signature');

            return;
        }

        $key = $this->seenKey($payload, 'gfaltcha_reported_');
        if ($reason !== Challenge::REASON_EXPIRED || $key === null || ! $this->claim($key, self::SEEN_FOR)) {
            return;
        }

        if (isset($context['expired_for'])) {
            $message .= sprintf(': %d s past expiry', (int) $context['expired_for']);
        }

        do_action('gds/monitoring/report', 'altcha', $message, false);
    }

    /**
     * One-time-use enforcement. A signed challenge stays verifiable until it
     * expires, so without this a bot could solve the proof once and replay the
     * same payload across many submissions, paying the proof-of-work cost only
     * once. We remember each challenge's unique signature for
     * {@see self::SEEN_FOR} and reject any payload we've already accepted.
     *
     * Only called after a successful verify(), so we never store fingerprints
     * for forged/garbage payloads. Returns false (don't block) when the payload
     * can't be fingerprinted — verify() already vouched for it.
     */
    private function isReplay(string $payload): bool
    {
        $key = $this->seenKey($payload);

        return $key !== null && ! $this->claim($key, self::SEEN_FOR);
    }

    /**
     * Records a key the first time it is seen, and says whether this call was
     * that first time. A transient's get-then-set let any number of
     * simultaneous submissions of one solved proof through, so the write
     * itself decides: wp_cache_add() is add-if-absent in a persistent object
     * cache, and without one an INSERT IGNORE on the transient's option row.
     * Both are where get_transient() reads, so wasAccepted() sees them.
     */
    private function claim(string $key, int $ttl): bool
    {
        if (wp_using_ext_object_cache()) {
            return wp_cache_add($key, 1, 'transient', $ttl);
        }

        global $wpdb;
        $insert = fn (): int => (int) $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')",
            '_transient_'.$key,
            '1',
        ));

        // A row there already is a claim, unless it expired: get_transient()
        // deletes an expired one, and then the insert decides again.
        if ($insert() === 0 && (get_transient($key) || $insert() === 0)) {
            return false;
        }

        update_option('_transient_timeout_'.$key, time() + $ttl, false);

        return true;
    }

    /**
     * Whether a payload was accepted before, without recording it. Asked for an
     * expired proof, which can't verify any more.
     */
    private function wasAccepted(string $payload): bool
    {
        $key = $this->seenKey($payload);

        return $key !== null && (bool) get_transient($key);
    }

    private function seenKey(string $payload, string $prefix = 'gfaltcha_seen_'): ?string
    {
        $fingerprint = $this->challenge()->fingerprint($payload);

        return $fingerprint === null
            ? null
            : $prefix.substr(hash('sha256', $fingerprint['signature']), 0, 32);
    }

    /**
     * @param  array<string, mixed>  $form
     */
    public function enqueueScripts(array $form, bool $is_ajax): void
    {
        if (! $this->shouldProtect($form)) {
            return;
        }

        wp_enqueue_script(
            self::SCRIPT_HANDLE,
            Plugin::getInstance()->url.'build/widget.js',
            [],
            Plugin::VERSION,
            ['strategy' => 'defer', 'in_footer' => true],
        );
    }

    /**
     * @param  array<string, mixed>  $form
     */
    private function shouldProtect(array $form): bool
    {
        /**
         * Filters whether ALTCHA should protect this form. The default is
         * derived from the add-on settings — opt-in via the global "Enable for
         * all forms" toggle or the per-form toggle (see {@see Settings}). Pass
         * a hard-coded boolean here to override the saved settings, e.g. to
         * force protection on a specific form ID regardless of its toggle.
         */
        return (bool) apply_filters(
            'genero/gravityforms_altcha/should_protect',
            Settings::isEnabledForForm($form),
            $form,
        );
    }

    private function challenge(): Challenge
    {
        return new Challenge(Plugin::getInstance()->hmacKey());
    }

    private function errorMessage(): string
    {
        /**
         * Filters the validation message shown when a submission fails the
         * captcha. Keep it generic — telling bots exactly what failed is a
         * minor information leak.
         */
        return (string) apply_filters(
            'genero/gravityforms_altcha/error_message',
            __('Sorry, your submission could not be verified. Please reload the page and try again.', 'gravityforms-altcha'),
        );
    }
}
