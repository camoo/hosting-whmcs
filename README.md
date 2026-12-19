# Camoo.Hosting WHMCS registrar module

This module integrates WHMCS with the Camoo.Hosting reseller API.

The module targets the API contract available in the local Camoo.Hosting API
client project (`~/Projects/osting_api`, the available checkout corresponding
to the requested `sting_api` path):

- `POST /auth`
- `POST /domains/availability`
- `POST /domains/register`
- `POST /domains/renew`
- `POST /domains/validate-transfer` and `POST /domains/transfer`
- `GET /domains/details`
- `POST /domains/modify-nameservers`
- `POST /domains/theft-protection/enable|disable`
- `POST /contacts/add`

## Installation

Copy `camoo.php` to:

```text
<WHMCS>/modules/registrars/camoo.php
```

Then activate **Camoo.Hosting** under `Configuration → System Settings →
Domain Registrars` and enter the reseller email and password. The default API
endpoint is `https://api.camoo.hosting/v1`.

The module creates `mod_camoo_domains` on the first successful registration.
It stores the remote Camoo domain ID against the WHMCS domain ID because the
API's renew, details, nameserver, and lock endpoints address domains by ID.

## Supported WHMCS operations

Registration, renewal, transfer, availability checks, domain details,
nameservers, registrar lock, synchronization, and contact payload conversion
are implemented. The API currently exposes contact add/edit but no read-by-
domain contact endpoint, so `GetContactDetails` returns the WHMCS contact
values and registration creates the required Camoo contact records.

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
