<?php

declare(strict_types=1);

namespace App\Lab\Passkeys;

use RuntimeException;

/**
 * A throwaway self-signed certificate for the https phase, made with PHP's
 * own openssl extension (nothing downloaded, nothing installed).
 *
 * WebAuthn refuses a page with a certificate error, so the browser is told to
 * trust this one key by its SPKI pin (--ignore-certificate-errors-spki-list),
 * which makes the connection count as valid rather than ignored. The key is
 * made per run, in the run directory, and serves loopback only.
 */
final class PasskeysCertificate
{
    /** Writes cert.pem and key.pem into $dir; returns the base64 SHA-256 SPKI pin. */
    public static function make(string $host, string $dir): string
    {
        $config = tempnam(sys_get_temp_dir(), 'flabs-ossl');
        file_put_contents($config, "[req]\ndistinguished_name=dn\n[dn]\n[ext]\nsubjectAltName=DNS:{$host}\nbasicConstraints=critical,CA:FALSE\nkeyUsage=critical,digitalSignature\nextendedKeyUsage=serverAuth\n");

        try {
            $options = ['config' => $config, 'digest_alg' => 'sha256'];
            $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'] + $options);
            $csr = $key === false ? false : openssl_csr_new(['commonName' => $host], $key, $options);
            $cert = $csr === false ? false : openssl_csr_sign($csr, null, $key, 2, $options + ['x509_extensions' => 'ext'], random_int(1, PHP_INT_MAX));
            if ($cert === false || ! openssl_x509_export($cert, $pem) || ! openssl_pkey_export($key, $keyPem, null, $options)) {
                throw new RuntimeException('openssl could not make the certificate: '.(openssl_error_string() ?: 'no detail'));
            }
        } finally {
            @unlink($config);
        }

        file_put_contents($dir.'/cert.pem', $pem);
        file_put_contents($dir.'/key.pem', $keyPem);

        return self::spki($pem);
    }

    /** The base64 SHA-256 of a certificate's SubjectPublicKeyInfo, as Chromium pins it. */
    public static function spki(string $pem): string
    {
        $public = openssl_pkey_get_details(openssl_pkey_get_public($pem) ?: throw new RuntimeException('Not a certificate.'))['key'];
        $der = base64_decode((string) preg_replace('/-----[^-]+-----|\s/', '', $public), true);

        return base64_encode(hash('sha256', (string) $der, true));
    }
}
