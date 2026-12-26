<?php

declare(strict_types=1);

namespace App\Lab\GitAdapter;

use RuntimeException;

/**
 * A throwaway self-signed certificate for the fake provider's API, made with
 * PHP's own openssl extension (nothing downloaded, nothing installed). Its
 * subjectAltName is the loopback address the twins are given, so it verifies
 * normally once trusted: Node through NODE_EXTRA_CA_CERTS, PHP through
 * curl.cainfo and openssl.cafile. Made per run, in the run directory.
 */
final class GitAdapterCertificate
{
    /** Writes cert.pem and key.pem into $dir. */
    public static function make(string $dir): void
    {
        $config = tempnam(sys_get_temp_dir(), 'flabs-ossl');
        file_put_contents($config, "[req]\ndistinguished_name=dn\n[dn]\n[ext]\nsubjectAltName=IP:127.0.0.1\nbasicConstraints=critical,CA:FALSE\nkeyUsage=critical,digitalSignature\nextendedKeyUsage=serverAuth\n");

        try {
            $options = ['config' => $config, 'digest_alg' => 'sha256'];
            $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'] + $options);
            $csr = $key === false ? false : openssl_csr_new(['commonName' => '127.0.0.1'], $key, $options);
            $cert = $csr === false ? false : openssl_csr_sign($csr, null, $key, 2, $options + ['x509_extensions' => 'ext'], random_int(1, PHP_INT_MAX));
            if ($cert === false || ! openssl_x509_export($cert, $pem) || ! openssl_pkey_export($key, $keyPem, null, $options)) {
                throw new RuntimeException('openssl could not make the certificate: '.(openssl_error_string() ?: 'no detail'));
            }
        } finally {
            @unlink($config);
        }

        file_put_contents($dir.'/cert.pem', $pem);
        file_put_contents($dir.'/key.pem', $keyPem);
    }
}
