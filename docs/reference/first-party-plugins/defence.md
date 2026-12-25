# Magna Defence (`magna/defence`)

> Verified against Magna core 1.7.6 and Plugin SDK 1.9.0 (2026-12-26). Covers public core and SDK seams only.

"Security hardening: login protection, request firewall, integrity scanning" (core README). Status: **Not yet public**; its source and internals are not documented here.

A security plugin like it plugs in through public seams that any plugin can use:

| SDK contract (`Magna\Contracts\`) | Use |
|---|---|
| `CaptchaProvider` | the captcha implementation bound in the container |
| `RegistersCaptchaSurfaces` / `CaptchaSurface` | declare forms that can be captcha-protected |
| `RegistersLoginChecks` / `LoginCheck` / `FailMode` | add checks to a login surface |

To protect your own form, declare a surface and validate with core's `Magna\Auth\Captcha\Rules\Captcha` rule, which passes when no provider is enabled; put it only on rate-limited routes. Keep your plugin working when Defence is absent. See [platform-services.md](../platform-services.md) and [frontend-forms-and-i18n.md](../frontend-forms-and-i18n.md).
