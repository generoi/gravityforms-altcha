<?php

declare(strict_types=1);

namespace Genero\GravityFormsAltcha\Tests\Mocked;

use Brain\Monkey\Functions;
use Genero\GravityFormsAltcha\Integration;
use Genero\GravityFormsAltcha\Plugin;
use ReflectionMethod;

/**
 * Exercises Integration::isReplay() — one-time-use dedup over transients, and
 * the don't-block-when-unparseable guard.
 */
class ReplayTest extends MockedTestCase
{
    /** @var array<string, mixed> */
    private array $store = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->store = [];

        // hmacKey(): the filter returns null (returnArg), so get_option supplies it.
        Functions\when('apply_filters')->returnArg(2);
        Functions\when('plugin_dir_path')->returnArg(1);
        Functions\when('plugin_dir_url')->returnArg(1);
        Functions\when('get_option')->justReturn('0123456789abcdef0123456789abcdef');
        Functions\when('get_transient')->alias(fn ($k) => $this->store[$k] ?? false);
        Functions\when('wp_using_ext_object_cache')->justReturn(true);
        Functions\when('wp_cache_add')->alias(function ($k, $v) {
            if (isset($this->store[$k])) {
                return false;
            }
            $this->store[$k] = $v;

            return true;
        });

        // Integration::isReplay() builds a Challenge via Plugin::getInstance().
        Plugin::getInstance(dirname(__DIR__, 2).'/gravityforms-altcha.php');
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wpdb']);
        parent::tearDown();
    }

    private function isReplay(string $payload): bool
    {
        $method = new ReflectionMethod(Integration::class, 'isReplay');
        $method->setAccessible(true);

        return $method->invoke(new Integration, $payload);
    }

    private function payloadWithSignature(string $signature): string
    {
        return base64_encode(json_encode([
            'challenge' => [
                'signature' => $signature,
                'parameters' => ['expiresAt' => time() + 600],
            ],
            'solution' => ['counter' => 1, 'derivedKey' => 'ab'],
        ]));
    }

    public function test_first_use_passes_then_replay_is_blocked(): void
    {
        $payload = $this->payloadWithSignature('aaaa1111');

        $this->assertFalse($this->isReplay($payload), 'first submission is not a replay');
        $this->assertTrue($this->isReplay($payload), 'second submission of the same payload is a replay');
    }

    public function test_distinct_challenges_do_not_collide(): void
    {
        $this->assertFalse($this->isReplay($this->payloadWithSignature('sig-a')));
        $this->assertFalse($this->isReplay($this->payloadWithSignature('sig-b')));
    }

    public function test_unparseable_payload_is_not_treated_as_replay(): void
    {
        $this->assertFalse($this->isReplay('not-base64-or-json'));
    }

    /**
     * Without a persistent object cache the option row's unique name decides:
     * of two simultaneous submissions only one INSERT IGNORE adds the row, so
     * a get-then-set race can't let both through.
     */
    public function test_without_an_object_cache_the_insert_decides(): void
    {
        Functions\when('wp_using_ext_object_cache')->justReturn(false);
        Functions\when('update_option')->justReturn(true);
        $GLOBALS['wpdb'] = new class
        {
            public string $options = 'wp_options';

            /** @var array<string, true> */
            public array $rows = [];

            public function prepare(string $query, ...$args): string
            {
                return $args[0];
            }

            public function query(string $name): int
            {
                if (isset($this->rows[$name])) {
                    return 0;
                }
                $this->rows[$name] = true;

                return 1;
            }
        };
        $payload = $this->payloadWithSignature('sig-db');

        $this->assertFalse($this->isReplay($payload), 'the first insert claims it');
        // A second request in flight: its own get_transient() can't see the
        // claim yet, but its insert finds the row.
        $this->assertTrue($this->isReplay($payload), 'the second insert finds the row');
    }

    /**
     * An expired claim's row is still in the table until get_transient()
     * finds it expired and deletes it; the insert then claims it anew.
     */
    public function test_without_an_object_cache_an_expired_row_is_claimed_again(): void
    {
        Functions\when('wp_using_ext_object_cache')->justReturn(false);
        Functions\when('update_option')->justReturn(true);
        $GLOBALS['wpdb'] = new class
        {
            public string $options = 'wp_options';

            public int $inserts = 0;

            public function prepare(string $query, ...$args): string
            {
                return $args[0];
            }

            public function query(string $name): int
            {
                // The leftover row blocks the first insert; get_transient()
                // (stubbed as expired: false) removed it before the second.
                return ++$this->inserts === 1 ? 0 : 1;
            }
        };

        $this->assertFalse($this->isReplay($this->payloadWithSignature('sig-expired-row')));
        $this->assertSame(2, $GLOBALS['wpdb']->inserts);
    }
}
