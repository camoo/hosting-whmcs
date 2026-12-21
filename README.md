# Camoo.Hosting WHMCS registrar module

## API Endpoints

See the [Camoo.Hosting API reference](https://api-doc.camoo.hosting/) for authentication, request parameters, and response examples.

- `POST /auth`
- `POST /domains/availability`
- `POST /domains/register`
- `POST /domains/renew`
- `POST /domains/validate-transfer` and `POST /domains/transfer`
- `GET /domains/details`
- `POST /domains/modify-nameservers`
- `POST /domains/theft-protection/enable|disable`
- `GET /domains/dnssec/list` and `GET /domains/dnssec/status` (.cm domains)
- `POST /domains/dnssec/generate` and `POST /domains/dnssec/apply` (.cm domains on Camoo authoritative nameservers)
- `POST /domains/dnssec/add` (.cm domains on external nameservers)
- `POST /domains/dnssec/delete` (.cm domains)
- `POST /contacts/add`

## Installation

Copy `camoo.php` and `templates/dnssec.tpl` to:

```text
<WHMCS>/modules/registrars/camoo/camoo.php
<WHMCS>/modules/registrars/camoo/templates/dnssec.tpl
```

Then activate **Camoo.Hosting** under `Configuration → System Settings →
Domain Registrars` and enter the reseller email and password. The default API
endpoint is `https://api.camoo.hosting/v1`.

The module creates `mod_camoo_domains` on the first successful registration.
It stores the remote Camoo domain ID against the WHMCS domain ID because the
API's renew, details, nameserver, and lock endpoints address domains by ID.

## Supported WHMCS operations

Registration, renewal, transfer, availability checks, domain details,
nameservers, registrar lock, synchronization, `.cm` DNSSEC management (both
internal Camoo nameservers via generate/status/apply and external nameservers
via DS add/delete in the client area and admin custom buttons), and contact
payload conversion are implemented. The API currently exposes contact add/edit
but no read-by-domain contact endpoint, so `GetContactDetails` returns the
WHMCS contact values and registration creates the required Camoo contact
records.

## Configuration notes

- Use HTTPS for the API endpoint.
- Keep TLS verification enabled in production.
- Camoo.Hosting requires at least two nameservers for registration and
  nameserver changes.
- The module sends requests as `multipart/form-data`, matching the API
  contract.

## Local checks

```bash
php -l camoo.php
php tests/smoke.php
```
