<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\User;
use CBOR\ByteStringObject;
use CBOR\MapItem;
use CBOR\MapObject;
use CBOR\NegativeIntegerObject;
use CBOR\UnsignedIntegerObject;
use Laravel\Passkeys\Support\WebAuthn;
use OpenSSLAsymmetricKey;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Symfony\Component\Uid\Uuid;
use Webauthn\CredentialRecord;
use Webauthn\TrustPath\EmptyTrustPath;

/**
 * A passkey with a real key pair, so that a test signs in through the real route and its real checks.
 */
final readonly class SoftwarePasskey
{
    private function __construct(private string $id, private OpenSSLAsymmetricKey $key, private string $userHandle) {}

    public static function registerFor(User $user): self
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        assert($key instanceof OpenSSLAsymmetricKey);
        $point = openssl_pkey_get_details($key)['ec'];
        $id = random_bytes(16);

        // The COSE form of an ES256 public key: key type EC2, algorithm ES256, curve P-256 and the point.
        $publicKey = (string) MapObject::create([
            MapItem::create(UnsignedIntegerObject::create(1), UnsignedIntegerObject::create(2)),
            MapItem::create(UnsignedIntegerObject::create(3), NegativeIntegerObject::create(-7)),
            MapItem::create(NegativeIntegerObject::create(-1), UnsignedIntegerObject::create(1)),
            MapItem::create(NegativeIntegerObject::create(-2), ByteStringObject::create(str_pad((string) $point['x'], 32, "\0", STR_PAD_LEFT))),
            MapItem::create(NegativeIntegerObject::create(-3), ByteStringObject::create(str_pad((string) $point['y'], 32, "\0", STR_PAD_LEFT))),
        ]);

        $record = CredentialRecord::create($id, 'public-key', [], 'none', EmptyTrustPath::create(), Uuid::fromString('00000000-0000-0000-0000-000000000000'), $publicKey, $user->getPasskeyUserHandle(), 0);

        $user->passkeys()->create([
            'name' => 'Phone',
            'credential_id' => Base64UrlSafe::encodeUnpadded($id),
            'credential' => json_decode(WebAuthn::toJson($record), true),
        ]);

        return new self($id, $key, $user->getPasskeyUserHandle());
    }

    /**
     * The answer to the options of `GET /passkeys/login/options`, as the browser posts it.
     *
     * @param  array{challenge: string, rpId: string}  $options
     * @return array<string, mixed>
     */
    public function answer(array $options): array
    {
        $client = (string) json_encode(['type' => 'webauthn.get', 'challenge' => $options['challenge'], 'origin' => config('app.url'), 'crossOrigin' => false], JSON_UNESCAPED_SLASHES);
        // The relying party, the flags "present" and "verified", and a counter that moved.
        $authenticator = hash('sha256', $options['rpId'], true).chr(0b101).pack('N', 1);
        openssl_sign($authenticator.hash('sha256', $client, true), $signature, $this->key, OPENSSL_ALGO_SHA256);

        return [
            'id' => Base64UrlSafe::encodeUnpadded($this->id),
            'rawId' => Base64UrlSafe::encodeUnpadded($this->id),
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => Base64UrlSafe::encodeUnpadded($client),
                'authenticatorData' => Base64UrlSafe::encodeUnpadded($authenticator),
                'signature' => Base64UrlSafe::encodeUnpadded($signature),
                'userHandle' => Base64UrlSafe::encodeUnpadded($this->userHandle),
            ],
        ];
    }
}
