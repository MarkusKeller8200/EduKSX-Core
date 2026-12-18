<?php

namespace EduKSX\Core\Backup;

use RuntimeException;

/**
 * Verschlüsselung der Sicherungen mit dem öffentlichen Schlüssel des Betriebs (KONZEPT-DATENSICHERUNG SI3, SI4; #278).
 * libsodium: ein Zufallsschlüssel je Sicherung, versiegelt für den öffentlichen Schlüssel (`crypto_box_seal`, X25519);
 * der Inhalt als Strom mit `crypto_secretstream_xchacha20poly1305` in Stücken zu 64 KiB. Der Server kennt nur den
 * öffentlichen Schlüssel und kann die Datei nach dem Schreiben nicht mehr öffnen. Ohne gültigen Schlüssel gibt es keine
 * Sicherung; eine unverschlüsselte Rückfallstufe gibt es nicht.
 *
 * Aufbau der Datei: `EDUKSXB1` · Kennung des Schlüssels (16 Zeichen) · versiegelter Schlüssel (80 Byte) · Kopf des
 * Stroms (24 Byte) · Stücke (Länge als 4 Byte, big-endian, und Inhalt); das letzte Stück trägt die Marke FINAL.
 * Abgeschnittene, vertauschte oder veränderte Stücke erkennt {@see decrypt()}.
 *
 * @experimental
 */
final class BackupCipher
{
    public const MAGIC = 'EDUKSXB1';

    public const CHUNK = 65536;

    private const KEY_ID_LENGTH = 16;

    /** @var resource */
    private $out;

    private string $state;

    private string $buffer = '';

    private int $bytes = 0;

    private bool $finished = false;

    private readonly \HashContext $hash;

    /** @param  resource  $out */
    private function __construct($out, string $publicKey)
    {
        $this->out = $out;
        $this->hash = hash_init('sha256');
        $key = sodium_crypto_secretstream_xchacha20poly1305_keygen();
        [$this->state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
        $sealed = sodium_crypto_box_seal($key, $publicKey);
        sodium_memzero($key);
        $this->write(self::MAGIC.self::keyId($publicKey).$sealed.$header);
    }

    /**
     * Verschlüsselten Strom in $out beginnen. Wirft {@see BackupRefused}, wenn der Schlüssel fehlt oder ungültig ist.
     *
     * @param  resource  $out
     */
    public static function begin($out, ?string $publicKey = null): self
    {
        return new self($out, $publicKey ?? self::configuredKey());
    }

    /** Klartext anhängen; verschlüsselt wird in Stücken zu 64 KiB. */
    public function push(string $plain): void
    {
        if ($this->finished) {
            throw new RuntimeException('Strom ist bereits abgeschlossen.');
        }
        $this->buffer .= $plain;
        while (strlen($this->buffer) >= self::CHUNK) {
            $chunk = substr($this->buffer, 0, self::CHUNK);
            $this->buffer = substr($this->buffer, self::CHUNK);
            $this->chunk($chunk, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE);
        }
    }

    /** @return array{bytes: int, sha256: string} Grösse und Prüfsumme der verschlüsselten Datei */
    public function finish(): array
    {
        if (! $this->finished) {
            $this->chunk($this->buffer, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
            $this->buffer = '';
            $this->finished = true;
            sodium_memzero($this->state);
        }

        return ['bytes' => $this->bytes, 'sha256' => hash_final(hash_copy($this->hash))];
    }

    /**
     * Datei öffnen (Wiederherstellen #281, Tests): $keypair ist das Schlüsselpaar des Betriebs (base64,
     * `sodium_crypto_box_keypair`). Jedes Stück Klartext geht an $sink. Wirft bei falschem Schlüssel und bei jeder
     * Veränderung.
     *
     * @param  resource  $in
     * @param  \Closure(string): void  $sink
     */
    public static function decrypt($in, string $keypair, \Closure $sink): void
    {
        self::requireSodium();
        $pair = base64_decode($keypair, true);
        if ($pair === false || strlen($pair) !== SODIUM_CRYPTO_BOX_KEYPAIRBYTES) {
            throw new RuntimeException('Schlüsselpaar ungültig.');
        }
        $head = self::read($in, strlen(self::MAGIC) + self::KEY_ID_LENGTH + SODIUM_CRYPTO_BOX_SEALBYTES + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
        if (! str_starts_with($head, self::MAGIC)) {
            throw new RuntimeException('Keine Sicherung im Format von EduKSX.');
        }
        $offset = strlen(self::MAGIC) + self::KEY_ID_LENGTH;
        $sealedLength = SODIUM_CRYPTO_BOX_SEALBYTES + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES;
        $key = sodium_crypto_box_seal_open(substr($head, $offset, $sealedLength), $pair);
        sodium_memzero($pair);
        if ($key === false) {
            throw new RuntimeException('Die Sicherung lässt sich mit diesem Schlüssel nicht öffnen.');
        }
        $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull(substr($head, $offset + $sealedLength), $key);
        sodium_memzero($key);
        while (true) {
            $length = self::read($in, 4);
            $size = unpack('N', $length)[1] ?? 0;
            if (! is_int($size) || $size < SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES || $size > self::CHUNK + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES) {
                throw new RuntimeException('Die Sicherung ist beschädigt.');
            }
            $result = sodium_crypto_secretstream_xchacha20poly1305_pull($state, self::read($in, $size));
            if ($result === false) {
                throw new RuntimeException('Die Sicherung ist beschädigt oder verändert.');
            }
            [$plain, $tag] = $result;
            if ($plain !== '') {
                $sink($plain);
            }
            if ($tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) {
                if (fread($in, 1) !== '') {
                    throw new RuntimeException('Die Sicherung enthält Daten nach dem Ende.');
                }

                return;
            }
        }
    }

    /** @return array{public_key: string, keypair: string} base64; das Schlüsselpaar bleibt beim Betrieb, nie auf dem Server */
    public static function generateKeypair(): array
    {
        self::requireSodium();
        $pair = sodium_crypto_box_keypair();

        return ['public_key' => base64_encode(sodium_crypto_box_publickey($pair)), 'keypair' => base64_encode($pair)];
    }

    /** Kennung des öffentlichen Schlüssels (16 Hex-Zeichen), steht im Manifest und am Anfang der Datei. */
    public static function keyId(string $publicKey): string
    {
        return substr(hash('sha256', 'eduksx-backup|'.$publicKey), 0, self::KEY_ID_LENGTH);
    }

    public static function configuredKeyValid(): bool
    {
        return self::decodeKey(config('eduksx.backups.public_key')) !== null;
    }

    /** Öffentlicher Schlüssel aus `eduksx.backups.public_key` (roh); wirft {@see BackupRefused}, wenn er fehlt. */
    public static function configuredKey(): string
    {
        self::requireSodium();
        $key = self::decodeKey(config('eduksx.backups.public_key'));
        if ($key === null) {
            throw new BackupRefused('Öffentlicher Schlüssel des Betriebs fehlt oder ist ungültig (EDUKSX_BACKUP_PUBLIC_KEY).', 'key');
        }

        return $key;
    }

    private static function decodeKey(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        $raw = base64_decode($value, true);

        return $raw !== false && strlen($raw) === SODIUM_CRYPTO_BOX_PUBLICKEYBYTES ? $raw : null;
    }

    private function chunk(string $plain, int $tag): void
    {
        $cipher = sodium_crypto_secretstream_xchacha20poly1305_push($this->state, $plain, '', $tag);
        $this->write(pack('N', strlen($cipher)).$cipher);
    }

    private function write(string $bytes): void
    {
        if (fwrite($this->out, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('Sicherung konnte nicht geschrieben werden.');
        }
        hash_update($this->hash, $bytes);
        $this->bytes += strlen($bytes);
    }

    /** @param  resource  $in */
    private static function read($in, int $length): string
    {
        $data = '';
        while (strlen($data) < $length) {
            $part = fread($in, $length - strlen($data));
            if ($part === false || $part === '') {
                throw new RuntimeException('Die Sicherung ist unvollständig.');
            }
            $data .= $part;
        }

        return $data;
    }

    private static function requireSodium(): void
    {
        if (! function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push')) {
            throw new BackupRefused('Die PHP-Erweiterung sodium fehlt.', 'sodium');
        }
    }
}
