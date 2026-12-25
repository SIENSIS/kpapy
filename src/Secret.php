<?php

declare(strict_types=1);

namespace Kpapy;

use Kpapy\Config\Kpapy as KpapyConfig;
use RuntimeException;

/**
 * Clau secreta de la llibreria (emmascarar identificadors, signar URL de fitxers).
 *
 * Origen: Config\Kpapy::$maskKey, la clau d'encriptació de CodeIgniter o, si no n'hi ha
 * cap, writable/kpapy/mask.key (es crea la primera vegada). Cada ús en deriva una clau pròpia.
 */
final class Secret
{
    public static function key(KpapyConfig $config, string $purpose): string
    {
        return self::derive($config, 'kpapy-' . $purpose);
    }

    /**
     * Clau derivada amb una etiqueta exacta (HMAC-SHA256 de l'etiqueta amb la clau d'origen).
     */
    public static function derive(KpapyConfig $config, string $label): string
    {
        return hash_hmac('sha256', $label, self::source($config), true);
    }

    /**
     * Xifra i autentica un text perquè el client el retorni sense poder-lo llegir ni canviar
     * (base64url). El mateix text dona sempre el mateix resultat: així els ETag no canvien.
     */
    public static function seal(KpapyConfig $config, string $purpose, string $text): string
    {
        $iv     = substr(hash_hmac('sha256', $text, self::key($config, $purpose . '-iv'), true), 0, 12);
        $cipher = openssl_encrypt($text, 'aes-256-gcm', self::key($config, $purpose), OPENSSL_RAW_DATA, $iv, $tag);

        if ($cipher === false) {
            throw new RuntimeException(lang('Kpapy.exceptions.maskFailed'));
        }

        return rtrim(strtr(base64_encode($iv . $tag . $cipher), '+/', '-_'), '=');
    }

    /**
     * Text de seal(), o null si no és vàlid.
     */
    public static function open(KpapyConfig $config, string $purpose, string $sealed): ?string
    {
        $raw = base64_decode(strtr($sealed, '-_', '+/'), true);

        if ($raw === false || strlen($raw) < 29) {
            return null;
        }

        $text = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key($config, $purpose), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));

        return $text === false ? null : $text;
    }

    private static function source(KpapyConfig $config): string
    {
        $key = $config->maskKey;

        if ($key !== '') {
            if (strlen($key) < 32) {
                throw new RuntimeException(lang('Kpapy.exceptions.maskKeyTooShort'));
            }

            return $key;
        }

        $encryption = config('Encryption');

        if ($encryption !== null && is_string($encryption->key) && $encryption->key !== '') {
            // Una clau curta permetria trobar-la a partir d'un codi: el mateix mínim que $maskKey, en bytes
            if (strlen($encryption->key) < 16) {
                throw new RuntimeException(lang('Kpapy.exceptions.encryptionKeyTooShort'));
            }

            return $encryption->key;
        }

        return self::fileKey(WRITEPATH . 'kpapy' . DIRECTORY_SEPARATOR . 'mask.key');
    }

    private static function fileKey(string $file): string
    {
        if (! is_file($file)) {
            $dir = dirname($file);

            if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
                throw new RuntimeException(lang('Kpapy.exceptions.cannotCreateDir', [$dir]));
            }

            $handle = @fopen($file, 'xb');

            if ($handle !== false) {
                fwrite($handle, bin2hex(random_bytes(32)));
                fclose($handle);
                @chmod($file, 0600);
            }
        }

        for ($try = 0; strlen($key = trim((string) @file_get_contents($file))) !== 64 && $try < 3; $try++) {
            usleep(50000);
        }

        if (strlen($key) !== 64 || ! ctype_xdigit($key)) {
            throw new RuntimeException(lang('Kpapy.exceptions.invalidKeyFile', [$file]));
        }

        return hex2bin($key);
    }
}
