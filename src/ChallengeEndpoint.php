<?php

namespace Genero\GravityFormsAltcha;

class ChallengeEndpoint
{
    public const NAMESPACE = 'genero/gravityforms-altcha/v1';

    public const ROUTE = '/challenge';

    public static function register(): void
    {
        add_action('rest_api_init', [self::class, 'registerRoutes']);
    }

    public static function registerRoutes(): void
    {
        register_rest_route(self::NAMESPACE, self::ROUTE, [
            'methods' => 'GET',
            'callback' => [self::class, 'handle'],
            'permission_callback' => '__return_true',
        ]);
    }

    public static function handle(\WP_REST_Request $request): \WP_REST_Response
    {
        // The widget appends the form id (see Integration::injectWidget) so the
        // per-form cost setting applies. Absent/invalid → global/default cost.
        $formId = $request->get_param('form_id');
        $formId = is_numeric($formId) ? (int) $formId : null;

        $challenge = (new Challenge(Plugin::getInstance()->hmacKey(), self::costFor($formId)))->create();

        // The widget calls this on every form render, so caches between the
        // browser and PHP must not pin one challenge to multiple visitors: only
        // the first of them gets through. `private` is for Fastly, which stores
        // a `no-store` response for its default hour.
        $response = new \WP_REST_Response($challenge->toArray());
        $response->header('Cache-Control', 'private, no-store');

        return $response;
    }

    /**
     * The proof-of-work cost a form's challenges are issued at, and that its
     * submissions must have been solved at.
     */
    public static function costFor(?int $formId): int
    {
        /**
         * Filters the proof-of-work cost (PBKDF2 iterations per attempt). The
         * default is resolved from the per-form / global ALTCHA settings (see
         * {@see Settings::costForForm()}); the form id is passed for context.
         * Higher is more expensive for bots but slower on low-end devices.
         */
        return (int) apply_filters('genero/gravityforms_altcha/cost', Settings::costForForm($formId), $formId);
    }

    public static function url(?int $formId = null): string
    {
        $url = rest_url(self::NAMESPACE.self::ROUTE);

        return $formId !== null ? add_query_arg('form_id', $formId, $url) : $url;
    }
}
