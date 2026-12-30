<?php

declare(strict_types=1);

namespace Genero\GravityFormsAltcha\Tests;

use AltchaOrg\Altcha\Algorithm\Pbkdf2;
use AltchaOrg\Altcha\Altcha;
use AltchaOrg\Altcha\CreateChallengeOptions;
use AltchaOrg\Altcha\Payload;
use AltchaOrg\Altcha\SolveChallengeOptions;
use Genero\GravityFormsAltcha\Challenge;
use PHPUnit\Framework\TestCase;

class ChallengeTest extends TestCase
{
    private const SECRET = 'test-secret';

    public function test_create_returns_challenge_with_signature(): void
    {
        $challenge = (new Challenge(self::SECRET))->create();

        $this->assertNotNull($challenge->signature);
        $this->assertNotEmpty($challenge->parameters->salt);
        $this->assertSame(Challenge::DEFAULT_COST, $challenge->parameters->cost);
    }

    public function test_verify_accepts_valid_solution(): void
    {
        $altcha = new Altcha(self::SECRET);
        $challenge = (new Challenge(self::SECRET, cost: 1000))->create();

        $solution = $altcha->solveChallenge(new SolveChallengeOptions(
            algorithm: new Pbkdf2,
            challenge: $challenge,
        ));
        $this->assertNotNull($solution);

        $payload = (new Payload($challenge, $solution))->toBase64();

        $this->assertTrue((new Challenge(self::SECRET))->verify($payload));
    }

    public function test_verify_rejects_empty_payload(): void
    {
        $this->assertFalse((new Challenge(self::SECRET))->verify(''));
    }

    public function test_verify_rejects_garbage_payload(): void
    {
        $this->assertFalse((new Challenge(self::SECRET))->verify('!!!not-base64!!!'));
    }

    public function test_verify_rejects_payload_signed_with_different_secret(): void
    {
        $altcha = new Altcha('attacker-secret');
        $foreign = (new Challenge('attacker-secret', cost: 1000))->create();

        $solution = $altcha->solveChallenge(new SolveChallengeOptions(
            algorithm: new Pbkdf2,
            challenge: $foreign,
        ));
        $this->assertNotNull($solution);

        $payload = (new Payload($foreign, $solution))->toBase64();

        $this->assertFalse((new Challenge(self::SECRET))->verify($payload));
    }

    public function test_verify_rejects_payload_with_garbled_solution(): void
    {
        $altcha = new Altcha(self::SECRET);
        $challenge = (new Challenge(self::SECRET, cost: 1000))->create();

        $solution = $altcha->solveChallenge(new SolveChallengeOptions(
            algorithm: new Pbkdf2,
            challenge: $challenge,
        ));
        $this->assertNotNull($solution);

        $arr = (new Payload($challenge, $solution))->toArray();
        $arr['solution']['derivedKey'] = str_repeat('0', strlen($arr['solution']['derivedKey']));
        $payload = base64_encode(json_encode($arr));

        $this->assertFalse((new Challenge(self::SECRET))->verify($payload));
    }

    /**
     * @return array{0: \AltchaOrg\Altcha\Challenge, 1: string} challenge + base64 payload
     */
    private function solvedPayload(int $expiresSeconds = 600): array
    {
        $altcha = new Altcha(self::SECRET);
        $challenge = (new Challenge(self::SECRET, cost: 1000, expiresSeconds: $expiresSeconds))->create();

        $solution = $altcha->solveChallenge(new SolveChallengeOptions(
            algorithm: new Pbkdf2,
            challenge: $challenge,
        ));
        $this->assertNotNull($solution);

        return [$challenge, (new Payload($challenge, $solution))->toBase64()];
    }

    public function test_fingerprint_returns_signature_and_expiry(): void
    {
        [$challenge, $payload] = $this->solvedPayload();

        $fingerprint = (new Challenge(self::SECRET))->fingerprint($payload);

        $this->assertIsArray($fingerprint);
        $this->assertSame($challenge->signature, $fingerprint['signature']);
        $this->assertSame($challenge->parameters->expiresAt, $fingerprint['expiresAt']);
    }

    public function test_fingerprint_is_stable_for_the_same_payload(): void
    {
        [, $payload] = $this->solvedPayload();
        $challenge = new Challenge(self::SECRET);

        $this->assertSame(
            $challenge->fingerprint($payload),
            $challenge->fingerprint($payload),
        );
    }

    public function test_fingerprint_differs_across_challenges(): void
    {
        // Two independently issued challenges — as two concurrent visitors would
        // get — must never share a fingerprint, so replay dedup can't collide
        // between distinct users.
        [, $a] = $this->solvedPayload();
        [, $b] = $this->solvedPayload();
        $challenge = new Challenge(self::SECRET);

        $this->assertNotSame(
            $challenge->fingerprint($a)['signature'],
            $challenge->fingerprint($b)['signature'],
        );
    }

    public function test_fingerprint_returns_null_for_unparseable_payloads(): void
    {
        $challenge = new Challenge(self::SECRET);

        $this->assertNull($challenge->fingerprint(''));
        $this->assertNull($challenge->fingerprint('!!!not-base64!!!'));
        $this->assertNull($challenge->fingerprint(base64_encode('not json')));
        $this->assertNull($challenge->fingerprint(base64_encode(json_encode(['no' => 'signature']))));
    }

    public function test_classify_accepts_a_valid_solution(): void
    {
        [, $payload] = $this->solvedPayload();

        $this->assertSame(Challenge::REASON_OK, (new Challenge(self::SECRET))->classify($payload));
    }

    public function test_classify_reports_missing_for_an_empty_payload(): void
    {
        $this->assertSame(Challenge::REASON_MISSING, (new Challenge(self::SECRET))->classify(''));
    }

    public function test_classify_reports_malformed_for_undecodable_payloads(): void
    {
        $challenge = new Challenge(self::SECRET);

        $this->assertSame(Challenge::REASON_MALFORMED, $challenge->classify('!!!not-base64!!!'));
        $this->assertSame(Challenge::REASON_MALFORMED, $challenge->classify(base64_encode('not json')));
        $this->assertSame(
            Challenge::REASON_MALFORMED,
            $challenge->classify(base64_encode(json_encode(['challenge' => 'wrong-shape']))),
        );
    }

    /**
     * The distinction this whole classification exists for: a visitor who sat on
     * a long form past the validity window must be distinguishable from an
     * attacker posting a forged proof.
     */
    public function test_classify_reports_expired_separately_from_invalid(): void
    {
        [, $payload] = $this->solvedPayload(expiresSeconds: -10);

        $this->assertSame(Challenge::REASON_EXPIRED, (new Challenge(self::SECRET))->classify($payload));
    }

    public function test_classify_reports_invalid_signature_for_a_foreign_challenge(): void
    {
        $altcha = new Altcha('attacker-secret');
        $foreign = (new Challenge('attacker-secret', cost: 1000))->create();

        $solution = $altcha->solveChallenge(new SolveChallengeOptions(
            algorithm: new Pbkdf2,
            challenge: $foreign,
        ));
        $this->assertNotNull($solution);

        $payload = (new Payload($foreign, $solution))->toBase64();

        $this->assertSame(
            Challenge::REASON_INVALID_SIGNATURE,
            (new Challenge(self::SECRET))->classify($payload),
        );
    }

    public function test_classify_reports_invalid_solution_for_a_garbled_answer(): void
    {
        [$challenge, $payload] = $this->solvedPayload();

        $arr = json_decode(base64_decode($payload, true), true);
        $arr['solution']['derivedKey'] = str_repeat('0', strlen($arr['solution']['derivedKey']));

        $this->assertSame(
            Challenge::REASON_INVALID_SOLUTION,
            (new Challenge(self::SECRET))->classify(base64_encode(json_encode($arr))),
        );
    }

    /**
     * altcha-org/altcha skips the HMAC and expiry checks when the payload has
     * no `signature` / `expiresAt`, so an attacker could pick cost 1 and an
     * empty key prefix and post one precomputed string forever.
     */
    public function test_classify_rejects_an_unsigned_self_chosen_challenge(): void
    {
        $parameters = [
            'algorithm' => 'PBKDF2/SHA-256',
            'nonce' => '00',
            'salt' => '00',
            'cost' => 1,
            'keyPrefix' => '',
        ];
        $derivedKey = bin2hex(hash_pbkdf2('sha256', hex2bin('00').pack('N', 0), hex2bin('00'), 1, 32, true));
        $payload = base64_encode(json_encode([
            'challenge' => ['parameters' => $parameters],
            'solution' => ['counter' => 0, 'derivedKey' => $derivedKey],
        ]));

        $this->assertSame(Challenge::REASON_MALFORMED, (new Challenge(self::SECRET))->classify($payload));
        $this->assertFalse((new Challenge(self::SECRET))->verify($payload));
    }

    public function test_classify_rejects_an_empty_signature(): void
    {
        [, $payload] = $this->solvedPayload();

        $arr = json_decode(base64_decode($payload, true), true);
        $arr['challenge']['signature'] = '';

        $this->assertSame(
            Challenge::REASON_MALFORMED,
            (new Challenge(self::SECRET))->classify(base64_encode(json_encode($arr))),
        );
    }

    public function test_classify_rejects_a_signed_challenge_without_expiry(): void
    {
        $altcha = new Altcha(self::SECRET);
        $challenge = $altcha->createChallenge(new CreateChallengeOptions(
            algorithm: new Pbkdf2,
            cost: 1000,
        ));

        $solution = $altcha->solveChallenge(new SolveChallengeOptions(
            algorithm: new Pbkdf2,
            challenge: $challenge,
        ));
        $this->assertNotNull($solution);

        $payload = (new Payload($challenge, $solution))->toBase64();

        $this->assertSame(Challenge::REASON_MALFORMED, (new Challenge(self::SECRET))->classify($payload));
    }

    /**
     * The library checks the expiry before the signature; a made-up payload
     * with a past expiresAt must not pass for one of ours that ran out.
     */
    public function test_classify_reports_invalid_signature_for_a_forged_expired_challenge(): void
    {
        [, $payload] = $this->solvedPayload(expiresSeconds: -10);

        $arr = json_decode(base64_decode($payload, true), true);
        $arr['challenge']['signature'] = str_repeat('ab', 32);

        $this->assertSame(
            Challenge::REASON_INVALID_SIGNATURE,
            (new Challenge(self::SECRET))->classify(base64_encode(json_encode($arr))),
        );
    }

    /**
     * A challenge fetched for a cheaper form's cost doesn't pass on a form
     * that asks for more; the cost is signed, so it can't be raised after.
     */
    public function test_classify_rejects_a_challenge_below_the_forms_cost(): void
    {
        [, $payload] = $this->solvedPayload();
        $challenge = new Challenge(self::SECRET);

        $this->assertSame(Challenge::REASON_COST, $challenge->classify($payload, 1001));
        $this->assertSame(Challenge::REASON_OK, $challenge->classify($payload, 1000));
    }

    public function test_verify_agrees_with_classify(): void
    {
        [, $valid] = $this->solvedPayload();
        [, $expired] = $this->solvedPayload(expiresSeconds: -10);
        $challenge = new Challenge(self::SECRET);

        $this->assertTrue($challenge->verify($valid));
        $this->assertFalse($challenge->verify($expired));
        $this->assertFalse($challenge->verify(''));
    }

    public function test_clamp_cost_constrains_to_bounds(): void
    {
        $this->assertSame(Challenge::MIN_COST, Challenge::clampCost(1));
        $this->assertSame(Challenge::MIN_COST, Challenge::clampCost(Challenge::MIN_COST - 1));
        $this->assertSame(Challenge::MAX_COST, Challenge::clampCost(Challenge::MAX_COST + 1));
        $this->assertSame(250000, Challenge::clampCost(250000));
        $this->assertGreaterThanOrEqual(Challenge::MIN_COST, Challenge::DEFAULT_COST);
        $this->assertLessThanOrEqual(Challenge::MAX_COST, Challenge::DEFAULT_COST);
    }
}
