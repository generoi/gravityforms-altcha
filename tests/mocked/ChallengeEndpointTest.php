<?php

declare(strict_types=1);

namespace Genero\GravityFormsAltcha\Tests\Mocked;

use Brain\Monkey\Functions;
use Genero\GravityFormsAltcha\ChallengeEndpoint;
use Genero\GravityFormsAltcha\Plugin;
use Mockery;

class ChallengeEndpointTest extends MockedTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Functions\when('plugin_dir_path')->returnArg(1);
        Functions\when('plugin_dir_url')->returnArg(1);
        Functions\when('get_option')->justReturn('0123456789abcdef0123456789abcdef');

        Plugin::getInstance(dirname(__DIR__, 2).'/gravityforms-altcha.php');
    }

    /**
     * Fastly stores a response that only says `no-store`, and then hands one
     * single-use challenge to every visitor.
     */
    public function test_a_challenge_is_kept_out_of_shared_caches(): void
    {
        $request = Mockery::mock('WP_REST_Request');
        $request->shouldReceive('get_param')->with('form_id')->andReturn('7');

        Mockery::mock('overload:WP_REST_Response')
            ->shouldReceive('header')
            ->once()
            ->with('Cache-Control', 'private, no-store');

        ChallengeEndpoint::handle($request);
    }
}
