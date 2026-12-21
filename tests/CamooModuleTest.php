<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

define('WHMCS', true);
require_once dirname(__DIR__) . '/camoo.php';

final class CamooModuleTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['_camoo_request_tokens'] = array();
        $GLOBALS['_camoo_http_transport'] = null;
    }

    protected function tearDown(): void
    {
        $GLOBALS['_camoo_request_tokens'] = array();
        $GLOBALS['_camoo_http_transport'] = null;
    }

    public function testMetadataUsesRegistrarApiVersion(): void
    {
        self::assertSame(
            array('DisplayName' => 'Camoo.Hosting', 'APIVersion' => '1.1'),
            camoo_MetaData()
        );
    }

    public function testSupportedCompoundTldIsParsedBeforeTheLastLabel(): void
    {
        self::assertSame(
            array('domain' => 'example.co.cm', 'sld' => 'example', 'tld' => 'co.cm'),
            _camoo_split_domain('EXAMPLE.CO.CM')
        );
    }

    public function testNameserversAreExtractedFromTheApiShape(): void
    {
        self::assertSame(
            array('ns1.example.cm', 'ns2.example.cm'),
            _camoo_result_nameservers(array('ns' => 'ns1.example.cm,ns2.example.cm'))
        );
        self::assertSame(
            array('ns1.camoogroup.com', 'ns2.camoogroup.com'),
            _camoo_result_nameservers(array('ns' => array('ns1.camoogroup.com', 'ns2.camoogroup.com')))
        );
    }

    public function testConfigurationRejectsPlainHttp(): void
    {
        $this->expectException(InvalidArgumentException::class);
        camoo_config_validate(array('api_endpoint' => 'http://localhost', 'email' => 'user@example.com', 'password' => 'secret'));
    }

    public function testTransferValidationParsesIntegerStatusAndLegacyScalar(): void
    {
        self::assertTrue(_camoo_transfer_is_allowed(array('status' => 1)));
        self::assertFalse(_camoo_transfer_is_allowed(array('status' => 0)));
        self::assertTrue(_camoo_transfer_is_allowed(array('value' => true)));
        self::assertFalse(_camoo_transfer_is_allowed(array('value' => false)));
        self::assertFalse(_camoo_transfer_is_allowed(array()));
    }

    public function testTransferDomainRejectsWhenApiReturnsIntegerStatusZero(): void
    {
        $calls = array();
        $GLOBALS['_camoo_http_transport'] = static function (array $params, string $method, string $path, array $data, ?string $token) use (&$calls): array {
            $calls[] = array($method, $path, $data);
            if ($path === 'auth') {
                return array('status' => 200, 'body' => array('status' => 'OK', 'result' => array('access_token' => 'tok')), 'raw' => '');
            }
            if ($path === 'domains/validate-transfer') {
                return array('status' => 200, 'body' => array('status' => 'OK', 'result' => array('status' => 0)), 'raw' => '');
            }

            throw new RuntimeException('Unexpected API call: ' . $path);
        };

        $result = camoo_TransferDomain($this->baseParams(array(
            'domainname' => 'votredomaine.cm',
            'eppcode' => 'AUTH-123',
            'ns1' => 'ns1.example.cm',
            'ns2' => 'ns2.example.cm',
        )));

        self::assertArrayHasKey('error', $result);
        self::assertStringContainsString('rejected', $result['error']);
        self::assertSame(array('auth', 'domains/validate-transfer'), array_column($calls, 1));
    }

    public function testTransferDomainSubmitsWhenApiReturnsIntegerStatusOneUsingFlatWhmcsParams(): void
    {
        $calls = array();
        $contactCounter = 100;
        $GLOBALS['_camoo_http_transport'] = static function (array $params, string $method, string $path, array $data, ?string $token) use (&$calls, &$contactCounter): array {
            $calls[] = array($method, $path, $data);
            if ($path === 'auth') {
                return array('status' => 200, 'body' => array('status' => 'OK', 'result' => array('access_token' => 'tok')), 'raw' => '');
            }
            if ($path === 'domains/validate-transfer') {
                return array('status' => 200, 'body' => array('status' => 'OK', 'result' => array('status' => 1)), 'raw' => '');
            }
            if ($path === 'contacts/add') {
                $contactCounter++;

                return array('status' => 200, 'body' => array('status' => 'OK', 'result' => array('id' => $contactCounter)), 'raw' => '');
            }
            if ($path === 'domains/transfer') {
                return array('status' => 200, 'body' => array('status' => 'OK', 'result' => array('id' => '9001', 'domain' => 'shop-apotheke.cm', 'message' => 'Domain transfer completed Successfully')), 'raw' => '');
            }

            throw new RuntimeException('Unexpected API call: ' . $path);
        };

        $result = camoo_TransferDomain($this->baseParams(array(
            'domainname' => 'shop-apotheke.cm',
            'regperiod' => 2,
            'eppcode' => 'EPP-SECRET-99',
            'ns1' => 'ns1.example.cm',
            'ns2' => 'ns2.example.cm',
            'firstname' => 'Jean',
            'lastname' => 'Dupont',
            'companyname' => 'Camoo Test SARL',
            'email' => 'jean@example.cm',
            'address1' => '123 Rue de la Joie',
            'city' => 'Douala',
            'state' => 'Littoral',
            'postcode' => '00237',
            'countrycode' => 'CM',
            'phonecc' => '237',
            'phonenumber' => '670112233',
        )));

        self::assertTrue($result['success']);
        $transferCall = $calls[count($calls) - 1];
        self::assertSame('domains/transfer', $transferCall[1]);
        self::assertSame('shop-apotheke.cm', $transferCall[2]['domain-name']);
        self::assertSame('EPP-SECRET-99', $transferCall[2]['auth-code']);
        self::assertSame(2, $transferCall[2]['years']);
        self::assertSame('101', $transferCall[2]['reg-contact-id']);
        self::assertSame('104', $transferCall[2]['billing-contact-id']);
    }

    public function testDomainDetailsParsesLiveApiFieldsForInfoLockAndSync(): void
    {
        $futureExpiry = strtotime('+1 year');
        $GLOBALS['_camoo_http_transport'] = static function (array $params, string $method, string $path) use ($futureExpiry): array {
            if ($path === 'auth') {
                return array('status' => 200, 'body' => array('status' => 'OK', 'result' => array('access_token' => 'tok')), 'raw' => '');
            }

            return array(
                'status' => 200,
                'body' => array(
                    'status' => 'OK',
                    'result' => array(
                        'id' => 3,
                        'domain-name' => 'ox6dev.com',
                        'exp-date' => $futureExpiry,
                        'theft_protection' => true,
                        'whois_privacy_protection' => true,
                        'suspended' => false,
                        'hidden' => false,
                        'ns' => array('ns1.camoogroup.com', 'ns2.camoogroup.com'),
                    ),
                ),
                'raw' => '',
            );
        };

        $params = $this->baseParams(array('remote_id' => '3', 'domainname' => 'ox6dev.com'));

        $info = camoo_GetDomainInformation($params);
        self::assertTrue($info['success']);
        self::assertSame('ox6dev.com', $info['domain']);
        self::assertSame(date('Y-m-d', $futureExpiry), $info['expirydate']);
        self::assertSame('active', $info['status']);
        self::assertTrue($info['transferlock']);
        self::assertTrue($info['idprotection']);
        self::assertSame(array('ns1.camoogroup.com', 'ns2.camoogroup.com'), $info['nameservers']);

        self::assertSame('locked', camoo_GetRegistrarLock($params));

        $sync = camoo_Sync($params);
        self::assertSame(array('active' => true, 'expirydate' => date('Y-m-d', $futureExpiry)), $sync);
    }

    public function testSyncMarksExpiredAndSuspendedDomainsAccurately(): void
    {
        $GLOBALS['_camoo_http_transport'] = static function (array $params, string $method, string $path): array {
            if ($path === 'auth') {
                return array('status' => 200, 'body' => array('status' => 'OK', 'result' => array('access_token' => 'tok')), 'raw' => '');
            }

            return array(
                'status' => 200,
                'body' => array(
                    'status' => 'OK',
                    'result' => array(
                        'id' => 742,
                        'domain-name' => 'votredomaine.cm',
                        'exp-date' => 1588524380,
                        'theft_protection' => false,
                        'suspended' => true,
                        'hidden' => true,
                        'ns' => array(),
                    ),
                ),
                'raw' => '',
            );
        };

        $params = $this->baseParams(array('remote_id' => '742', 'domainname' => 'votredomaine.cm'));

        $info = camoo_GetDomainInformation($params);
        self::assertSame('suspended', $info['status']);
        self::assertSame('unlocked', camoo_GetRegistrarLock($params));

        $sync = camoo_Sync($params);
        self::assertTrue($sync['expired']);
        self::assertSame(date('Y-m-d', 1588524380), $sync['expirydate']);
    }

    public function testPhoneParsingHandlesWhmcsDotSeparatedCountryCodes(): void
    {
        self::assertSame('33', _camoo_phone_country_code('+33.612345678'));
        self::assertSame('612345678', _camoo_phone_number('+33.612345678', '33'));

        self::assertSame('1', _camoo_phone_country_code('+1.5551234567'));
        self::assertSame('5551234567', _camoo_phone_number('+1.5551234567', '1'));

        self::assertSame('237', _camoo_phone_country_code('+237.670112233'));
        self::assertSame('670112233', _camoo_phone_number('+237.670112233', '237'));
    }

    public function testDnssecButtonsAndOperationsAreRestrictedToCmDomains(): void
    {
        $cmParams = $this->baseParams(array('domainname' => 'example.cm', 'remote_id' => '11735'));
        $coCmParams = $this->baseParams(array('domainname' => 'example.co.cm', 'remote_id' => '11736'));
        $comParams = $this->baseParams(array('domainname' => 'example.com', 'remote_id' => '900'));

        self::assertArrayHasKey('DNSSEC Management', camoo_ClientAreaCustomButtonArray($cmParams));
        self::assertArrayHasKey('DNSSEC Management', camoo_ClientAreaCustomButtonArray($coCmParams));
        self::assertSame(array(), camoo_ClientAreaCustomButtonArray($comParams));

        self::assertArrayHasKey('Generate DNSSEC (Internal NS)', camoo_AdminCustomButtonArray($cmParams));
        self::assertSame(array(), camoo_AdminCustomButtonArray($comParams));

        $rejected = camoo_GetDnssecRecords($comParams);
        self::assertArrayHasKey('error', $rejected);
        self::assertStringContainsString('.cm domains', $rejected['error']);
    }

    public function testDnssecInternalNameserverFlowGenerateStatusApplyAndList(): void
    {
        $calls = array();
        $digest = str_repeat('1A', 32);
        $GLOBALS['_camoo_http_transport'] = static function (array $params, string $method, string $path, array $data) use (&$calls, $digest): array {
            $calls[] = array($method, $path, $data);
            if ($path === 'auth') {
                return array('status' => 200, 'body' => array('status' => 'OK', 'result' => array('access_token' => 'tok')), 'raw' => '');
            }
            if ($path === 'domains/dnssec/generate') {
                return array('status' => 200, 'body' => array('status' => 'OK', 'result' => array('domain_id' => 11735, 'domain' => 'example.cm', 'state' => 'pending', 'message' => 'DNSSEC generation is queued.')), 'raw' => '');
            }
            if ($path === 'domains/dnssec/status') {
                return array('status' => 200, 'body' => array('status' => 'OK', 'result' => array('domain_id' => 11735, 'domain' => 'example.cm', 'nameserver_mode' => 'internal', 'can_generate' => true, 'can_apply' => true, 'has_unapplied_records' => true, 'state' => 'complete', 'message' => 'Ready to apply.')), 'raw' => '');
            }
            if ($path === 'domains/dnssec/apply') {
                return array('status' => 200, 'body' => array('status' => 'OK', 'result' => array('domain_id' => 11735, 'domain' => 'example.cm', 'applied_count' => 1, 'records' => array(array('id' => 91, 'key_tag' => 2371, 'algorithm' => 13, 'digest_type' => 2, 'digest' => $digest, 'source' => 'generated', 'status' => 'applied')), 'message' => 'DNSSEC DS record published to .cm registry Successfully')), 'raw' => '');
            }
            if ($path === 'domains/dnssec/list') {
                return array('status' => 200, 'body' => array('status' => 'OK', 'result' => array('domain_id' => 11735, 'domain' => 'example.cm', 'nameserver_mode' => 'internal', 'can_generate' => true, 'can_apply' => true, 'can_add_manual' => false, 'has_unapplied_records' => false, 'generation_state' => 'complete', 'records' => array(array('id' => 91, 'key_tag' => 2371, 'algorithm' => 13, 'digest_type' => 2, 'digest' => $digest, 'source' => 'generated', 'status' => 'applied')))), 'raw' => '');
            }

            throw new RuntimeException('Unexpected API call: ' . $path);
        };

        $params = $this->baseParams(array('domainid' => 50, 'domainname' => 'example.cm', 'remote_id' => '11735'));

        $generated = camoo_GenerateDnssec($params);
        self::assertTrue($generated['success']);
        self::assertSame('pending', $generated['state']);

        $status = camoo_GetDnssecStatus($params);
        self::assertTrue($status['success']);
        self::assertSame('internal', $status['nameserver_mode']);
        self::assertSame('complete', $status['state']);
        self::assertTrue($status['has_unapplied_records']);

        $applied = camoo_ApplyDnssec($params);
        self::assertTrue($applied['success']);
        self::assertSame(1, $applied['applied_count']);

        $listed = camoo_GetDnssecRecords($params);
        self::assertTrue($listed['success']);
        self::assertSame('internal', $listed['nameserver_mode']);
        self::assertTrue($listed['can_generate']);
        self::assertFalse($listed['can_add_manual']);
        self::assertCount(1, $listed['records']);

        self::assertSame(
            array('auth', 'domains/dnssec/generate', 'domains/dnssec/status', 'domains/dnssec/apply', 'domains/dnssec/list'),
            array_column($calls, 1)
        );
    }

    public function testDnssecExternalNameserverFlowAddValidateDeleteAndManageClientArea(): void
    {
        $calls = array();
        $digest = str_repeat('ab', 32);
        $GLOBALS['_camoo_http_transport'] = static function (array $params, string $method, string $path, array $data) use (&$calls, $digest): array {
            $calls[] = array($method, $path, $data);
            if ($path === 'auth') {
                return array('status' => 200, 'body' => array('status' => 'OK', 'result' => array('access_token' => 'tok')), 'raw' => '');
            }
            if ($path === 'domains/dnssec/add') {
                return array('status' => 200, 'body' => array('status' => 'OK', 'result' => array('id' => 88, 'domain_id' => 11735, 'domain' => 'example.cm', 'key_tag' => 2371, 'algorithm' => 13, 'digest_type' => 2, 'digest' => strtoupper($digest), 'source' => 'provided', 'status' => 'applied', 'message' => 'DNSSEC DS record added Successfully')), 'raw' => '');
            }
            if ($path === 'domains/dnssec/delete') {
                return array('status' => 200, 'body' => array('status' => 'OK', 'result' => array('id' => 88, 'domain_id' => 11735, 'domain' => 'example.cm', 'message' => 'DNSSEC DS record deleted Successfully')), 'raw' => '');
            }
            if ($path === 'domains/dnssec/list') {
                return array('status' => 200, 'body' => array('status' => 'OK', 'result' => array('domain_id' => 11735, 'domain' => 'example.cm', 'nameserver_mode' => 'external', 'can_generate' => false, 'can_apply' => false, 'can_add_manual' => true, 'has_unapplied_records' => false, 'generation_state' => 'complete', 'records' => array())), 'raw' => '');
            }

            throw new RuntimeException('Unexpected API call: ' . $path);
        };

        $params = $this->baseParams(array('domainid' => 50, 'domainname' => 'example.cm', 'remote_id' => '11735'));

        // Rejects SHA-1 digest_type before calling API.
        $invalid = camoo_AddDnssecRecord(array_merge($params, array(
            'key_tag' => 2371,
            'algorithm' => 13,
            'digest_type' => 1,
            'digest' => str_repeat('AB', 20),
        )));
        self::assertArrayHasKey('error', $invalid);
        self::assertStringContainsString('SHA-256', $invalid['error']);
        self::assertSame(array(), $calls);

        // Client area ManageDnssec handles POST add and renders template vars.
        $page = camoo_ManageDnssec(array_merge($params, array(
            '_post' => array(
                'dnssec_action' => 'add',
                'key_tag' => '2371',
                'algorithm' => '13',
                'digest_type' => '2',
                'digest' => '  ' . $digest . '  ',
            ),
        )));
        self::assertSame('dnssec', $page['templatefile']);
        self::assertSame('DNSSEC DS record added Successfully', $page['vars']['successMessage']);
        self::assertSame('', $page['vars']['errorMessage']);
        self::assertSame('external', $page['vars']['nameserver_mode']);
        self::assertTrue($page['vars']['can_add_manual']);
        self::assertSame(strtoupper($digest), $calls[1][2]['digest']);

        // Client area ManageDnssec handles POST delete.
        $deletePage = camoo_ManageDnssec(array_merge($params, array(
            '_post' => array(
                'dnssec_action' => 'delete',
                'ds_id' => '88',
            ),
        )));
        self::assertSame('DNSSEC DS record deleted Successfully', $deletePage['vars']['successMessage']);
        self::assertSame('', $deletePage['vars']['errorMessage']);

        // Missing ds_id is rejected without calling API.
        $badDelete = camoo_DeleteDnssecRecord($params);
        self::assertArrayHasKey('error', $badDelete);
        self::assertStringContainsString('ds_id', $badDelete['error']);
    }

    /** @param array<string,mixed> $extra @return array<string,mixed> */
    private function baseParams(array $extra = array()): array
    {
        return array_merge(array(
            'api_endpoint' => 'https://api.camoo.hosting/v1',
            'email' => 'reseller@example.cm',
            'password' => 'secret',
            'verify_ssl' => 'on',
        ), $extra);
    }
}
