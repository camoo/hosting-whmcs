<?php

declare(strict_types=1);

define('WHMCS', true);
require_once dirname(__DIR__) . '/camoo.php';

$tests = array(
    'metadata' => static function (): void {
        $metadata = camoo_MetaData();
        if ($metadata['DisplayName'] !== 'Camoo.Hosting' || $metadata['APIVersion'] !== '1.1') {
            throw new RuntimeException('Unexpected module metadata.');
        }
    },
    'configuration' => static function (): void {
        $config = camoo_getConfigArray();
        if ($config['api_endpoint']['Default'] !== CAMOO_API_DEFAULT_ENDPOINT) {
            throw new RuntimeException('Unexpected default API endpoint.');
        }
        if ($config['password']['Type'] !== 'password') {
            throw new RuntimeException('Reseller password is not protected.');
        }
    },
    'domain parsing' => static function (): void {
        $domain = _camoo_split_domain('Example.CO.CM');
        if ($domain['domain'] !== 'example.co.cm' || $domain['sld'] !== 'example' || $domain['tld'] !== 'co.cm') {
            throw new RuntimeException('Camoo domain parsing failed.');
        }
    },
    'nameserver extraction' => static function (): void {
        $nameservers = _camoo_result_nameservers(array('ns' => 'ns1.example.cm, ns2.example.cm'));
        if ($nameservers !== array('ns1.example.cm', 'ns2.example.cm')) {
            throw new RuntimeException('Nameserver parsing failed.');
        }
    },
    'transfer validation status codes' => static function (): void {
        if (!_camoo_transfer_is_allowed(array('status' => 1)) || _camoo_transfer_is_allowed(array('status' => 0))) {
            throw new RuntimeException('Integer transferability status handling failed.');
        }
    },
    'live details field parsing' => static function (): void {
        $sample = array('exp-date' => 1588524380, 'theft_protection' => true, 'suspended' => false);
        if (_camoo_expiry_date($sample) !== date('Y-m-d', 1588524380)) {
            throw new RuntimeException('exp-date parsing failed.');
        }
        if (!_camoo_extract_transfer_lock($sample)) {
            throw new RuntimeException('theft_protection parsing failed.');
        }
        if (_camoo_domain_status($sample) !== 'active') {
            throw new RuntimeException('Domain status derivation failed.');
        }
    },
    'invalid configuration' => static function (): void {
        try {
            camoo_config_validate(array('api_endpoint' => 'http://localhost', 'email' => 'x', 'password' => 'y'));
            throw new RuntimeException('Insecure endpoint was accepted.');
        } catch (InvalidArgumentException $exception) {
            // Expected.
        }
    },
);

foreach ($tests as $name => $test) {
    $test();
    echo "PASS {$name}\n";
}
