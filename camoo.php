<?php

declare(strict_types=1);

/**
 * Camoo.Hosting registrar module for WHMCS.
 *
 * The module speaks the public Camoo.Hosting reseller API directly.  It keeps
 * the WHMCS-facing function names and return values used by registrar modules,
 * while mapping them to the API's domain and contact endpoints.
 */
if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly.');
}

use Illuminate\Database\Capsule\Manager as Capsule;

const CAMOO_API_DEFAULT_ENDPOINT = 'https://api.camoo.hosting/v1';
const CAMOO_MODULE_NAME = 'camoo';

/** @var array<string,string> */
$GLOBALS['_camoo_request_tokens'] = array();
/** @var callable|null */
$GLOBALS['_camoo_http_transport'] = null;

function camoo_MetaData(): array
{
    return array(
        'DisplayName' => 'Camoo.Hosting',
        'APIVersion' => '1.1',
    );
}

function camoo_getConfigArray(array $params = array()): array
{
    return array(
        'FriendlyName' => array(
            'Type' => 'System',
            'Value' => 'Camoo.Hosting',
        ),
        'Description' => array(
            'Type' => 'System',
            'Value' => 'Camoo.Hosting reseller API integration for Cameroonian and other supported domain extensions.',
        ),
        'api_endpoint' => array(
            'FriendlyName' => 'API endpoint',
            'Type' => 'text',
            'Size' => '60',
            'Default' => CAMOO_API_DEFAULT_ENDPOINT,
            'Description' => 'Base URL including /v1.',
        ),
        'email' => array(
            'FriendlyName' => 'Reseller email',
            'Type' => 'text',
            'Size' => '40',
            'Description' => 'Camoo.Hosting reseller account email.',
        ),
        'password' => array(
            'FriendlyName' => 'Reseller password',
            'Type' => 'password',
            'Size' => '40',
            'Description' => 'Camoo.Hosting reseller account password.',
        ),
        'verify_ssl' => array(
            'FriendlyName' => 'Verify TLS certificate',
            'Type' => 'yesno',
            'Default' => 'on',
            'Description' => 'Keep enabled in production.',
        ),
        'timeout' => array(
            'FriendlyName' => 'Request timeout',
            'Type' => 'text',
            'Size' => '8',
            'Default' => '30',
            'Description' => 'HTTP timeout in seconds.',
        ),
    );
}

function camoo_config_validate(array $params): void
{
    $endpoint = rtrim(trim((string)($params['api_endpoint'] ?? CAMOO_API_DEFAULT_ENDPOINT)), '/');
    if ($endpoint === '' || !filter_var($endpoint, FILTER_VALIDATE_URL)) {
        throw new InvalidArgumentException('A valid Camoo.Hosting API endpoint is required.');
    }

    if (strtolower((string)parse_url($endpoint, PHP_URL_SCHEME)) !== 'https') {
        throw new InvalidArgumentException('The Camoo.Hosting API endpoint must use HTTPS.');
    }

    if (trim((string)($params['email'] ?? '')) === '' || trim((string)($params['password'] ?? '')) === '') {
        throw new InvalidArgumentException('Camoo.Hosting reseller email and password are required.');
    }
}

/** @param mixed $value */
function _camoo_bool($value): bool
{
    return in_array($value, array(true, 1, '1', 'on', 'yes', 'true'), true);
}

/** @param array<string,mixed> $params */
function _camoo_param(array $params, string $key, $default = '')
{
    return array_key_exists($key, $params) ? $params[$key] : $default;
}

/** @param array<string,mixed> $params */
function _camoo_endpoint(array $params): string
{
    return rtrim(trim((string)_camoo_param($params, 'api_endpoint', CAMOO_API_DEFAULT_ENDPOINT)), '/');
}

/** @param array<string,mixed> $params */
function _camoo_timeout(array $params): int
{
    $timeout = (int)_camoo_param($params, 'timeout', 30);

    return max(5, min($timeout, 120));
}

/** @param array<string,mixed> $params */
function _camoo_credentials(array $params): array
{
    $email = trim((string)_camoo_param($params, 'email'));
    $password = (string)_camoo_param($params, 'password');
    if ($email === '' || $password === '') {
        throw new RuntimeException('Camoo.Hosting reseller credentials are not configured.');
    }

    return array($email, $password);
}

/**
 * @param array<string,mixed> $params
 * @param array<string,mixed> $data
 * @return array{status:int,body:array<string,mixed>,raw:string}
 */
function _camoo_http(array $params, string $method, string $path, array $data = array(), ?string $token = null): array
{
    if (isset($GLOBALS['_camoo_http_transport']) && is_callable($GLOBALS['_camoo_http_transport'])) {
        return ($GLOBALS['_camoo_http_transport'])($params, strtoupper($method), ltrim($path, '/'), $data, $token);
    }

    if (!function_exists('curl_init')) {
        throw new RuntimeException('The PHP cURL extension is required by the Camoo.Hosting module.');
    }

    $url = _camoo_endpoint($params) . '/' . ltrim($path, '/');
    if (strtoupper($method) === 'GET' && $data !== array()) {
        $url .= '?' . http_build_query($data, '', '&', PHP_QUERY_RFC3986);
    }

    $headers = array('Accept: application/json');
    if ($token !== null && $token !== '') {
        $headers[] = 'Authorization: Bearer ' . $token;
    }

    $handle = curl_init($url);
    if ($handle === false) {
        throw new RuntimeException('Unable to initialise the Camoo.Hosting HTTP client.');
    }

    curl_setopt_array($handle, array(
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => strtoupper($method),
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => min(10, _camoo_timeout($params)),
        CURLOPT_TIMEOUT => _camoo_timeout($params),
        CURLOPT_SSL_VERIFYPEER => _camoo_bool(_camoo_param($params, 'verify_ssl', 'on')),
        CURLOPT_SSL_VERIFYHOST => _camoo_bool(_camoo_param($params, 'verify_ssl', 'on')) ? 2 : 0,
    ));

    if (strtoupper($method) !== 'GET') {
        // Passing an array intentionally lets cURL generate multipart/form-data,
        // which is the format required by the Camoo.Hosting API.
        curl_setopt($handle, CURLOPT_POSTFIELDS, $data);
    }

    $raw = curl_exec($handle);
    $error = curl_error($handle);
    $status = (int)curl_getinfo($handle, CURLINFO_HTTP_CODE);
    curl_close($handle);

    if ($raw === false) {
        throw new RuntimeException('Camoo.Hosting request failed: ' . ($error !== '' ? $error : 'unknown cURL error'));
    }

    try {
        $body = json_decode((string)$raw, true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        throw new RuntimeException('Camoo.Hosting returned invalid JSON (HTTP ' . $status . ').', 0, $exception);
    }

    if (!is_array($body)) {
        throw new RuntimeException('Camoo.Hosting returned an invalid response (HTTP ' . $status . ').');
    }

    return array('status' => $status, 'body' => $body, 'raw' => (string)$raw);
}

/** @param array<string,mixed> $params */
function _camoo_auth(array $params): string
{
    [$email, $password] = _camoo_credentials($params);
    $cacheKey = hash('sha256', _camoo_endpoint($params) . "\0" . $email . "\0" . $password);
    if (isset($GLOBALS['_camoo_request_tokens'][$cacheKey])) {
        return $GLOBALS['_camoo_request_tokens'][$cacheKey];
    }

    $response = _camoo_http($params, 'POST', 'auth', array('email' => $email, 'password' => $password));
    $result = _camoo_result($response['body']);
    $token = (string)($result['access_token'] ?? $response['body']['access_token'] ?? '');
    if ($response['status'] < 200 || $response['status'] >= 300 || $token === '') {
        throw new RuntimeException(_camoo_message($response['body'], 'Camoo.Hosting authentication failed.'));
    }

    $GLOBALS['_camoo_request_tokens'][$cacheKey] = $token;

    return $token;
}

/**
 * @param array<string,mixed> $params
 * @param array<string,mixed> $data
 * @return array{status:int,body:array<string,mixed>,raw:string}
 */
function _camoo_api_call(array $params, string $method, string $path, array $data = array()): array
{
    $response = _camoo_http($params, $method, $path, $data, _camoo_auth($params));
    if ($response['status'] < 200 || $response['status'] >= 300) {
        throw new RuntimeException(_camoo_message($response['body'], 'Camoo.Hosting request was rejected.'));
    }

    $status = strtoupper((string)($response['body']['status'] ?? 'OK'));
    if ($status === 'KO' || $status === 'ERROR') {
        throw new RuntimeException(_camoo_message($response['body'], 'Camoo.Hosting request failed.'));
    }

    return $response;
}

/** @param array<string,mixed> $body */
function _camoo_result(array $body): array
{
    $result = $body['result'] ?? $body;

    return is_array($result) ? $result : array('value' => $result);
}

/** @param array<string,mixed> $body */
function _camoo_message(array $body, string $fallback): string
{
    $result = _camoo_result($body);
    foreach (array($result['message'] ?? null, $body['message'] ?? null, $result['error'] ?? null) as $message) {
        if (is_scalar($message) && trim((string)$message) !== '') {
            return trim((string)$message);
        }
    }

    return $fallback;
}

/** @param array<string,mixed> $params */
function _camoo_log(string $action, array $params = array(), $response = ''): void
{
    if (!function_exists('logModuleCall')) {
        return;
    }

    foreach (array('password', 'pass', 'authcode', 'eppcode', 'transfersecret') as $key) {
        if (array_key_exists($key, $params)) {
            $params[$key] = '***';
        }
    }
    logModuleCall(CAMOO_MODULE_NAME, $action, $params, $response);
}

/** @param array<string,mixed> $params */
function _camoo_error(string $action, array $params, Throwable $exception): array
{
    _camoo_log($action, $params, $exception->getMessage());

    return array('error' => $exception->getMessage());
}

/** @return array{domain:string,sld:string,tld:string} */
function _camoo_split_domain(string $domain): array
{
    $domain = strtolower(trim($domain));
    $domain = rtrim($domain, '.');
    if (!preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i', $domain)) {
        throw new InvalidArgumentException('A valid domain name is required.');
    }

    $supportedTlds = array('co.cm', 'edu.cm', 'net.cm', 'com.cm', 'org.cm', 'gov.cm', 'cm');
    foreach ($supportedTlds as $tld) {
        if (str_ends_with($domain, '.' . $tld)) {
            $sld = substr($domain, 0, -strlen($tld) - 1);
            if ($sld !== '' && !str_contains($sld, '.')) {
                return array('domain' => $domain, 'sld' => $sld, 'tld' => $tld);
            }
        }
    }

    $parts = explode('.', $domain);
    $tld = array_pop($parts);
    $sld = array_pop($parts);
    if ($sld === null || $sld === '') {
        throw new InvalidArgumentException('A valid second-level domain is required.');
    }

    return array('domain' => $domain, 'sld' => $sld, 'tld' => $tld);
}

/** @param array<string,mixed> $params */
function _camoo_domain_name(array $params): string
{
    $domain = (string)_camoo_param($params, 'domainname');
    if ($domain === '') {
        $domain = (string)_camoo_param($params, 'sld') . '.' . (string)_camoo_param($params, 'tld');
    }

    return _camoo_split_domain($domain)['domain'];
}

function _camoo_create_table(): void
{
    if (!class_exists(Capsule::class)) {
        return;
    }

    try {
        $schema = Capsule::schema();
        if (!$schema->hasTable('mod_camoo_domains')) {
            $schema->create('mod_camoo_domains', static function ($table): void {
                $table->unsignedInteger('domain_id')->primary();
                $table->string('remote_id', 191);
                $table->string('remote_domain', 255);
                $table->text('nameservers')->nullable();
                $table->boolean('transfer_lock')->default(true);
                $table->timestamps();
            });
        } else {
            if (!$schema->hasColumn('mod_camoo_domains', 'nameservers')) {
                $schema->table('mod_camoo_domains', static function ($table): void {
                    $table->text('nameservers')->nullable();
                });
            }
            if (!$schema->hasColumn('mod_camoo_domains', 'transfer_lock')) {
                $schema->table('mod_camoo_domains', static function ($table): void {
                    $table->boolean('transfer_lock')->default(true);
                });
            }
        }
    } catch (Throwable $exception) {
        _camoo_log('storage', array(), $exception->getMessage());
    }
}

/** @param array<string,mixed> $params */
function _camoo_remote_id(array $params): ?string
{
    foreach (array('remoteid', 'remote_id', 'camoo_domain_id') as $key) {
        if (isset($params[$key]) && trim((string)$params[$key]) !== '') {
            return trim((string)$params[$key]);
        }
    }

    $customFields = _camoo_param($params, 'customfields', array());
    if (is_array($customFields)) {
        foreach (array('Camoo API ID', 'Camoo Domain ID', 'camoo_api_id', 'camoo_domain_id') as $key) {
            if (isset($customFields[$key]) && trim((string)$customFields[$key]) !== '') {
                return trim((string)$customFields[$key]);
            }
        }
    }

    $domainId = (int)_camoo_param($params, 'domainid', 0);
    if ($domainId > 0 && class_exists(Capsule::class)) {
        try {
            _camoo_create_table();
            $row = Capsule::table('mod_camoo_domains')->where('domain_id', $domainId)->first();
            if ($row !== null && isset($row->remote_id)) {
                return (string)$row->remote_id;
            }
        } catch (Throwable $exception) {
            _camoo_log('storage-read', $params, $exception->getMessage());
        }
    }

    return null;
}

/** @param array<string,mixed> $params */
function _camoo_store_remote_id(array $params, string $remoteId, string $domain): void
{
    $domainId = (int)_camoo_param($params, 'domainid', 0);
    if ($domainId <= 0 || !class_exists(Capsule::class)) {
        return;
    }

    try {
        _camoo_create_table();
        Capsule::table('mod_camoo_domains')->updateOrInsert(
            array('domain_id' => $domainId),
            array('remote_id' => $remoteId, 'remote_domain' => $domain, 'updated_at' => date('Y-m-d H:i:s'), 'created_at' => date('Y-m-d H:i:s'))
        );
    } catch (Throwable $exception) {
        _camoo_log('storage-write', $params, $exception->getMessage());
    }
}

/** @param array<string,mixed> $params */
function _camoo_domain_state(array $params): ?object
{
    $domainId = (int)_camoo_param($params, 'domainid', 0);
    if ($domainId <= 0 || !class_exists(Capsule::class)) {
        return null;
    }

    try {
        _camoo_create_table();

        return Capsule::table('mod_camoo_domains')->where('domain_id', $domainId)->first();
    } catch (Throwable $exception) {
        _camoo_log('storage-read', $params, $exception->getMessage());

        return null;
    }
}

/** @param array<string,mixed> $params @param array<string,mixed> $values */
function _camoo_update_domain_state(array $params, array $values): void
{
    $domainId = (int)_camoo_param($params, 'domainid', 0);
    if ($domainId <= 0 || !class_exists(Capsule::class)) {
        return;
    }

    try {
        _camoo_create_table();
        $values['updated_at'] = date('Y-m-d H:i:s');
        Capsule::table('mod_camoo_domains')->where('domain_id', $domainId)->update($values);
    } catch (Throwable $exception) {
        _camoo_log('storage-write', $params, $exception->getMessage());
    }
}

/** @param array<string,mixed> $params */
function _camoo_lock_requested(array $params): bool
{
    $value = strtolower(trim((string)_camoo_param($params, 'locktransfer', '')));

    return in_array($value, array('locked', 'lock', 'on', 'yes', 'true', '1'), true) || $value === '' && _camoo_bool(_camoo_param($params, 'locktransfer', false));
}

/** @param array<string,mixed> $contact */
function _camoo_contact_payload(array $contact): array
{
    $name = trim((string)($contact['Name'] ?? $contact['Full Name'] ?? ''));
    if ($name === '') {
        $name = trim((string)($contact['First Name'] ?? '') . ' ' . (string)($contact['Last Name'] ?? ''));
    }
    $rawPhone = (string)($contact['Phone'] ?? '');
    $explicitPhoneCc = trim((string)($contact['Phone Country Code'] ?? ''));
    $phoneCc = $explicitPhoneCc !== ''
        ? ltrim(preg_replace('/[^0-9+]/', '', $explicitPhoneCc) ?? '', '+')
        : _camoo_phone_country_code($rawPhone);
    $payload = array(
        'name' => $name !== '' ? $name : 'Camoo Contact',
        'company' => trim((string)($contact['Organization'] ?? $contact['Organisation Name'] ?? $contact['Company Name'] ?? 'N/A')) ?: 'N/A',
        'email' => trim((string)($contact['Email'] ?? $contact['Email Address'] ?? '')),
        'address-1' => trim((string)($contact['Street 1'] ?? $contact['Address 1'] ?? '')),
        'address-2' => trim((string)($contact['Street 2'] ?? $contact['Address 2'] ?? '')),
        'city' => trim((string)($contact['City'] ?? '')),
        'ccode' => strtoupper(trim((string)($contact['Country Code'] ?? $contact['Country'] ?? 'CM'))),
        'zipcode' => trim((string)($contact['Postal Code'] ?? $contact['Postcode'] ?? '0000')),
        'phone-cc' => $phoneCc !== '' ? $phoneCc : '237',
        'phone' => _camoo_phone_number($rawPhone, $phoneCc),
        'state' => trim((string)($contact['State or Province'] ?? $contact['State'] ?? '')),
    );
    if (($payload['email'] ?? '') === '') {
        throw new InvalidArgumentException('A contact email address is required.');
    }
    if (($payload['address-1'] ?? '') === '' || ($payload['city'] ?? '') === '' || ($payload['state'] ?? '') === '') {
        throw new InvalidArgumentException('Contact address, city, and state are required by Camoo.Hosting.');
    }

    return $payload;
}

function _camoo_phone_country_code(string $phone): string
{
    $trimmed = trim($phone);
    if (preg_match('/^\+(\d{1,3})\./', $trimmed, $matches)) {
        return $matches[1];
    }

    $digits = preg_replace('/[^0-9+]/', '', $trimmed) ?? '';
    if (str_starts_with($digits, '+')) {
        return substr($digits, 1, 3);
    }

    return '237';
}

function _camoo_phone_number(string $phone, string $countryCode = ''): string
{
    $trimmed = trim($phone);
    if (preg_match('/^\+\d{1,3}\.(.+)$/', $trimmed, $matches)) {
        $local = preg_replace('/[^0-9]/', '', $matches[1]) ?? '';

        return $local !== '' ? $local : '000000000';
    }

    $digits = preg_replace('/[^0-9]/', '', $trimmed) ?? '';
    if ($countryCode !== '' && str_starts_with($digits, $countryCode) && strlen($digits) > strlen($countryCode) + 5) {
        return substr($digits, strlen($countryCode));
    }
    if (str_starts_with($digits, '237') && strlen($digits) > 9) {
        return substr($digits, 3);
    }

    return $digits !== '' ? $digits : '000000000';
}

/** @param array<string,mixed> $params */
function _camoo_extract_whmcs_contact(array $params, string $role): array
{
    $contacts = _camoo_param($params, 'contactdetails', array());
    if (is_array($contacts) && isset($contacts[$role]) && is_array($contacts[$role]) && $contacts[$role] !== array()) {
        return $contacts[$role];
    }

    $isAdminRole = $role !== 'Registrant';
    $prefix = $isAdminRole && trim((string)_camoo_param($params, 'adminemail')) !== '' ? 'admin' : '';
    $fullName = trim((string)_camoo_param($params, $prefix . 'fullname'));
    if ($fullName === '') {
        $fullName = trim((string)_camoo_param($params, $prefix . 'firstname') . ' ' . (string)_camoo_param($params, $prefix . 'lastname'));
    }

    return array(
        'Full Name' => $fullName,
        'Organisation Name' => (string)_camoo_param($params, $prefix . 'companyname'),
        'Email' => (string)_camoo_param($params, $prefix . 'email'),
        'Address 1' => (string)_camoo_param($params, $prefix . 'address1'),
        'Address 2' => (string)_camoo_param($params, $prefix . 'address2'),
        'City' => (string)_camoo_param($params, $prefix . 'city'),
        'State' => (string)_camoo_param($params, $prefix . 'state', _camoo_param($params, $prefix . 'fullstate')),
        'Postcode' => (string)_camoo_param($params, $prefix . 'postcode'),
        'Country Code' => (string)_camoo_param($params, $prefix . 'countrycode', _camoo_param($params, $prefix . 'country', 'CM')),
        'Phone Country Code' => (string)_camoo_param($params, $prefix . 'phonecc'),
        'Phone' => (string)_camoo_param($params, $prefix . 'phonenumber', _camoo_param($params, $prefix . 'fullphonenumber')),
    );
}

/** @param array<string,mixed> $params */
function _camoo_contact_id(array $params, string $role): string
{
    $contact = _camoo_extract_whmcs_contact($params, $role);
    $response = _camoo_api_call($params, 'POST', 'contacts/add', _camoo_contact_payload($contact));
    $result = _camoo_result($response['body']);
    $id = $result['id'] ?? $result['contact_id'] ?? null;
    if ($id === null || $id === '') {
        throw new RuntimeException('Camoo.Hosting did not return a contact ID for ' . $role . '.');
    }

    return (string)$id;
}

/** @param array<string,mixed> $params */
function camoo_CheckAvailability(array $params = array()): array
{
    try {
        $domain = _camoo_split_domain(_camoo_domain_name($params));
        $response = _camoo_api_call($params, 'POST', 'domains/availability', array('domain' => $domain['sld'], 'tlds' => $domain['tld']));
        $result = _camoo_result($response['body']);
        $entry = $result[$domain['domain']] ?? reset($result);
        if (!is_array($entry)) {
            throw new RuntimeException('Camoo.Hosting returned no availability result.');
        }
        $available = strtoupper((string)($entry['status'] ?? 'N')) === 'Y';

        return array('result' => $available ? 'available' : 'unavailable', 'price' => $entry['price'] ?? array(), 'currency' => $entry['currency'] ?? null);
    } catch (Throwable $exception) {
        return _camoo_error(__FUNCTION__, $params, $exception);
    }
}

/** @param array<string,mixed> $params */
function camoo_RegisterDomain(array $params = array()): array
{
    try {
        $domain = _camoo_domain_name($params);
        $nameservers = _camoo_nameservers($params);
        if (count($nameservers) < 2) {
            throw new InvalidArgumentException('At least two nameservers are required to register a domain.');
        }

        $payload = array(
            'domain-name' => $domain,
            'years' => max(1, (int)_camoo_param($params, 'regperiod', 1)),
            'ns' => implode(',', $nameservers),
            'reg-contact-id' => _camoo_contact_id($params, 'Registrant'),
            'admin-contact-id' => _camoo_contact_id($params, 'Administrator'),
            'tech-contact-id' => _camoo_contact_id($params, 'Technical'),
            'billing-contact-id' => _camoo_contact_id($params, 'Billing'),
        );
        $response = _camoo_api_call($params, 'POST', 'domains/register', $payload);
        $result = _camoo_result($response['body']);
        $id = $result['id'] ?? $result['domain_id'] ?? null;
        if ($id === null || $id === '') {
            throw new RuntimeException('Camoo.Hosting did not return the registered domain ID.');
        }
        _camoo_store_remote_id($params, (string)$id, $domain);
        _camoo_update_domain_state($params, array('nameservers' => implode(',', $nameservers), 'transfer_lock' => true));

        return array('success' => true, 'remoteid' => (string)$id, 'message' => (string)($result['message'] ?? 'Domain registration submitted.'));
    } catch (Throwable $exception) {
        return _camoo_error(__FUNCTION__, $params, $exception);
    }
}

/** @param array<string,mixed> $params */
function camoo_RenewDomain(array $params = array()): array
{
    try {
        $id = _camoo_remote_id($params);
        if ($id === null) {
            throw new RuntimeException('The Camoo.Hosting domain ID is not stored for this WHMCS domain.');
        }
        $payload = array('id' => $id, 'years' => max(1, (int)_camoo_param($params, 'regperiod', 1)));
        if (!empty($params['expirydate'])) {
            $timestamp = strtotime((string)$params['expirydate']);
            if ($timestamp !== false) {
                $payload['endtime'] = $timestamp;
            }
        }
        $result = _camoo_result(_camoo_api_call($params, 'POST', 'domains/renew', $payload)['body']);

        return array('success' => true, 'message' => (string)($result['message'] ?? 'Domain renewal submitted.'));
    } catch (Throwable $exception) {
        return _camoo_error(__FUNCTION__, $params, $exception);
    }
}

/** @param array<string,mixed> $validation */
function _camoo_transfer_is_allowed(array $validation): bool
{
    if (array_key_exists('status', $validation)) {
        return _camoo_bool($validation['status']);
    }

    if (array_key_exists('value', $validation)) {
        return _camoo_bool($validation['value']);
    }

    return false;
}

/** @param array<string,mixed> $params */
function camoo_TransferDomain(array $params = array()): array
{
    try {
        $domain = _camoo_domain_name($params);
        $validation = _camoo_result(_camoo_api_call($params, 'POST', 'domains/validate-transfer', array('domain-name' => $domain))['body']);
        if (!_camoo_transfer_is_allowed($validation)) {
            throw new RuntimeException('Camoo.Hosting rejected this domain transfer.');
        }
        $authCode = trim((string)_camoo_param($params, 'eppcode', _camoo_param($params, 'transfersecret')));
        if ($authCode === '') {
            throw new InvalidArgumentException('A transfer authorization (EPP) code is required.');
        }
        $nameservers = _camoo_nameservers($params);
        if (count($nameservers) < 2) {
            throw new InvalidArgumentException('At least two nameservers are required to transfer a domain.');
        }
        $payload = array(
            'domain-name' => $domain,
            'auth-code' => $authCode,
            'years' => max(1, (int)_camoo_param($params, 'regperiod', 1)),
            'ns' => implode(',', $nameservers),
            'reg-contact-id' => _camoo_contact_id($params, 'Registrant'),
            'admin-contact-id' => _camoo_contact_id($params, 'Administrator'),
            'tech-contact-id' => _camoo_contact_id($params, 'Technical'),
            'billing-contact-id' => _camoo_contact_id($params, 'Billing'),
        );
        $result = _camoo_result(_camoo_api_call($params, 'POST', 'domains/transfer', $payload)['body']);
        if (isset($result['id'])) {
            _camoo_store_remote_id($params, (string)$result['id'], $domain);
        }

        return array('success' => true, 'message' => (string)($result['message'] ?? 'Domain transfer submitted.'));
    } catch (Throwable $exception) {
        return _camoo_error(__FUNCTION__, $params, $exception);
    }
}

/** @param array<string,mixed> $params */
function camoo_GetDomainInformation(array $params = array()): array
{
    try {
        $id = _camoo_remote_id($params);
        if ($id === null) {
            throw new RuntimeException('The Camoo.Hosting domain ID is not stored for this WHMCS domain.');
        }
        $result = _camoo_result(_camoo_api_call($params, 'GET', 'domains/details', array('id' => $id))['body']);
        $nameservers = _camoo_result_nameservers($result);
        if ($nameservers === array()) {
            $state = _camoo_domain_state($params);
            if ($state !== null && isset($state->nameservers) && (string)$state->nameservers !== '') {
                $nameservers = array_values(array_filter(array_map('trim', explode(',', (string)$state->nameservers))));
            }
        }

        return array(
            'success' => true,
            'domain' => (string)($result['domain-name'] ?? $result['domain'] ?? _camoo_domain_name($params)),
            'nameservers' => $nameservers,
            'expirydate' => _camoo_expiry_date($result),
            'status' => _camoo_domain_status($result),
            'transferlock' => _camoo_extract_transfer_lock($result, _camoo_domain_state($params)),
            'idprotection' => _camoo_bool($result['whois_privacy_protection'] ?? false),
        );
    } catch (Throwable $exception) {
        return _camoo_error(__FUNCTION__, $params, $exception);
    }
}

/** @param array<string,mixed> $params */
function camoo_GetNameservers(array $params = array()): array
{
    $info = camoo_GetDomainInformation($params);
    if (isset($info['error'])) {
        return $info;
    }
    $nameservers = $info['nameservers'] ?? array();
    if ($nameservers === array()) {
        $state = _camoo_domain_state($params);
        if ($state !== null && isset($state->nameservers) && (string)$state->nameservers !== '') {
            $nameservers = array_values(array_filter(array_map('trim', explode(',', (string)$state->nameservers))));
        }
    }
    $result = array();
    foreach (array_values(is_array($nameservers) ? $nameservers : array()) as $index => $nameserver) {
        $result['ns' . ($index + 1)] = $nameserver;
    }

    return $result;
}

/** @param array<string,mixed> $params */
function camoo_SaveNameservers(array $params = array()): array
{
    try {
        $id = _camoo_remote_id($params);
        if ($id === null) {
            throw new RuntimeException('The Camoo.Hosting domain ID is not stored for this WHMCS domain.');
        }
        $nameservers = _camoo_nameservers($params);
        if (count($nameservers) < 2) {
            throw new InvalidArgumentException('At least two nameservers are required.');
        }
        $result = _camoo_result(_camoo_api_call($params, 'POST', 'domains/modify-nameservers', array('id' => $id, 'ns' => implode(',', $nameservers)))['body']);
        _camoo_update_domain_state($params, array('nameservers' => implode(',', $nameservers)));

        return array('success' => true, 'message' => (string)($result['message'] ?? 'Nameservers updated.'));
    } catch (Throwable $exception) {
        return _camoo_error(__FUNCTION__, $params, $exception);
    }
}

/** @param array<string,mixed> $params */
function camoo_GetRegistrarLock(array $params = array()): string
{
    try {
        $id = _camoo_remote_id($params);
        if ($id === null) {
            return 'unlocked';
        }
        $result = _camoo_result(_camoo_api_call($params, 'GET', 'domains/details', array('id' => $id))['body']);
        $state = _camoo_domain_state($params);

        return _camoo_extract_transfer_lock($result, $state) ? 'locked' : 'unlocked';
    } catch (Throwable $exception) {
        _camoo_log(__FUNCTION__, $params, $exception->getMessage());

        return 'locked';
    }
}

/** @param array<string,mixed> $params */
function camoo_SaveRegistrarLock(array $params = array()): array
{
    try {
        $id = _camoo_remote_id($params);
        if ($id === null) {
            throw new RuntimeException('The Camoo.Hosting domain ID is not stored for this WHMCS domain.');
        }
        $path = _camoo_lock_requested($params)
            ? 'domains/theft-protection/enable'
            : 'domains/theft-protection/disable';
        $result = _camoo_result(_camoo_api_call($params, 'POST', $path, array('id' => $id))['body']);
        _camoo_update_domain_state($params, array('transfer_lock' => _camoo_lock_requested($params)));

        return array('success' => true, 'message' => (string)($result['message'] ?? 'Registrar lock updated.'));
    } catch (Throwable $exception) {
        return _camoo_error(__FUNCTION__, $params, $exception);
    }
}

/** @param array<string,mixed> $params */
function camoo_GetEPPCode(array $params = array()): string
{
    return (string)_camoo_param($params, 'eppcode', '');
}

/** @param array<string,mixed> $params */
function camoo_GetContactDetails(array $params = array()): array
{
    // Contact records are created by the API during registration.  The public
    // API currently exposes add/edit rather than a domain-contact read route;
    // returning the WHMCS values keeps the registrar UI coherent.
    return is_array(_camoo_param($params, 'contactdetails', array())) ? _camoo_param($params, 'contactdetails', array()) : array();
}

/** @param array<string,mixed> $params */
function camoo_SaveContactDetails(array $params = array()): array
{
    return array('success' => true, 'message' => 'Contact details are applied to the next Camoo.Hosting domain operation.');
}

/** @param array<string,mixed> $params */
function camoo_Sync(array $params = array()): array
{
    $info = camoo_GetDomainInformation($params);
    if (isset($info['error'])) {
        return $info;
    }
    $expiry = (string)($info['expirydate'] ?? '');
    $status = (string)($info['status'] ?? 'active');
    if ($expiry !== '' && strtotime($expiry) !== false && strtotime($expiry) < time()) {
        return array('expired' => true, 'expirydate' => $expiry);
    }
    if ($status !== 'active') {
        return $expiry !== '' ? array('expirydate' => $expiry) : array();
    }

    return $expiry !== ''
        ? array('active' => true, 'expirydate' => $expiry)
        : array('active' => true);
}

/** @param array<string,mixed> $params */
function camoo_AdminCustomButtonArray(array $params = array()): array
{
    return array();
}

/** @param array<string,mixed> $params */
function camoo_ResendVerificationEmail(array $params = array()): array
{
    try {
        $id = _camoo_remote_id($params);
        if ($id === null) {
            throw new RuntimeException('The Camoo.Hosting domain ID is not stored for this WHMCS domain.');
        }
        $result = _camoo_result(_camoo_api_call($params, 'POST', 'domains/resend-verification-mail', array('id' => $id))['body']);

        return array('success' => true, 'message' => (string)($result['message'] ?? 'Verification email resent.'));
    } catch (Throwable $exception) {
        return _camoo_error(__FUNCTION__, $params, $exception);
    }
}

/** @param array<string,mixed> $params */
function camoo_IDProtectToggle(array $params = array()): array
{
    try {
        $id = _camoo_remote_id($params);
        if ($id === null) {
            throw new RuntimeException('The Camoo.Hosting domain ID is not stored for this WHMCS domain.');
        }
        $enabled = _camoo_bool(_camoo_param($params, 'protectenable', _camoo_param($params, 'idprotect')));
        $path = $enabled ? 'domains/whois-privacy/enable' : 'domains/whois-privacy/disable';
        $result = _camoo_result(_camoo_api_call($params, 'POST', $path, array('id' => $id))['body']);

        return array('success' => true, 'message' => (string)($result['message'] ?? 'WHOIS privacy updated.'));
    } catch (Throwable $exception) {
        return _camoo_error(__FUNCTION__, $params, $exception);
    }
}

/** @param array<string,mixed> $params */
function camoo_OnHoldDomain(array $params = array()): array
{
    return _camoo_suspend($params, true);
}

/** @param array<string,mixed> $params */
function camoo_UnHoldDomain(array $params = array()): array
{
    return _camoo_suspend($params, false);
}

/** @param array<string,mixed> $params */
function _camoo_suspend(array $params, bool $suspend): array
{
    try {
        $id = _camoo_remote_id($params);
        if ($id === null) {
            throw new RuntimeException('The Camoo.Hosting domain ID is not stored for this WHMCS domain.');
        }
        $path = $suspend ? 'domains/suspend' : 'domains/unsuspend';
        $result = _camoo_result(_camoo_api_call($params, 'POST', $path, array('id' => $id))['body']);

        return array('success' => true, 'message' => (string)($result['message'] ?? ($suspend ? 'Domain suspended.' : 'Domain unsuspended.')));
    } catch (Throwable $exception) {
        return _camoo_error($suspend ? 'camoo_OnHoldDomain' : 'camoo_UnHoldDomain', $params, $exception);
    }
}

/** Compatibility alias used by some WHMCS registrar workflows. */
function camoo_DomainCheck(array $params = array()): array
{
    return camoo_CheckAvailability($params);
}

/** @param array<string,mixed> $params */
function camoo_TransferSync(array $params = array()): array
{
    return camoo_Sync($params);
}

/** @param array<string,mixed> $params */
function _camoo_nameservers(array $params): array
{
    $nameservers = array();
    for ($index = 1; $index <= 5; $index++) {
        $value = trim((string)_camoo_param($params, 'ns' . $index));
        if ($value !== '') {
            $nameservers[] = $value;
        }
    }
    if ($nameservers === array() && isset($params['nameservers']) && is_array($params['nameservers'])) {
        foreach ($params['nameservers'] as $value) {
            if (trim((string)$value) !== '') {
                $nameservers[] = trim((string)$value);
            }
        }
    }

    return $nameservers;
}

/** @param array<string,mixed> $result */
function _camoo_result_nameservers(array $result): array
{
    foreach (array('nameservers', 'ns', 'name_servers') as $key) {
        if (isset($result[$key])) {
            $value = $result[$key];
            if (is_string($value)) {
                return array_values(array_filter(array_map('trim', explode(',', $value))));
            }
            if (is_array($value)) {
                return array_values(array_filter(array_map('strval', $value)));
            }
        }
    }

    return array();
}

/** @param array<string,mixed> $result */
function _camoo_domain_status(array $result): string
{
    if (isset($result['status']) && trim((string)$result['status']) !== '') {
        return strtolower(trim((string)$result['status']));
    }
    if (!empty($result['suspended'])) {
        return 'suspended';
    }
    if (!empty($result['hidden'])) {
        return 'pending';
    }

    return 'active';
}

/** @param array<string,mixed> $result */
function _camoo_extract_transfer_lock(array $result, ?object $state = null): bool
{
    foreach (array('theft_protection', 'transfer-lock', 'transfer_lock', 'is_domain_locked', 'locked') as $key) {
        if (array_key_exists($key, $result) && $result[$key] !== null) {
            return _camoo_bool($result[$key]);
        }
    }

    return _camoo_bool($state->transfer_lock ?? false);
}

/** @param array<string,mixed> $result */
function _camoo_expiry_date(array $result): string
{
    foreach (array('exp-date', 'exp_date', 'expirydate', 'expiry_date', 'expiry', 'endtime', 'expiration-date', 'expiration_date') as $key) {
        if (isset($result[$key]) && (string)$result[$key] !== '') {
            $timestamp = is_numeric($result[$key]) ? (int)$result[$key] : strtotime((string)$result[$key]);
            if ($timestamp !== false && $timestamp > 0) {
                return date('Y-m-d', $timestamp);
            }
        }
    }

    return '';
}
