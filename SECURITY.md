# Security Policy

## Reporting a vulnerability

**Please do not report security vulnerabilities through public GitHub issues, discussions or pull requests.**

Report them privately through GitHub instead:

1. Go to the [Security tab](https://github.com/yorvolabs/canary-platform/security) of this repository.
2. Click **Report a vulnerability**.
3. Describe the issue. Include as much of the following as you can:
   - the affected package and version (`yorvolabs/canary`, `yorvolabs/canary-bridge-shopware`), and the Shopware version;
   - the relevant configuration (which `CANARY_*` settings are set; never send real tokens);
   - the request (method, path, headers, body) that gets past the checks, or steps to reproduce;
   - the impact: what a caller reaches that the checks should have refused.

Only the maintainers can see your report.

If you can't use GitHub, email [security@yorvolabs.com](mailto:security@yorvolabs.com) with the same details instead.

## What happens next

- We acknowledge your report within **3 working days**.
- We triage it and assess its severity within **5 working days**.
- For confirmed critical or high severity issues, we aim to release a fix within **14 days**.
- Once a fix is released, we publish a GitHub Security Advisory and credit you unless you prefer to stay anonymous.

## Good-faith research

We don't take legal action against you, or ask anyone else to, for security research that follows these rules:

- Report what you find to us privately first.
- Test on your own installation. On yorvolabs.com and quirecms.com, use only your own accounts and data.
- Access only what you need to show the problem. Don't keep, change or share other people's data.
- Don't degrade the service: no denial-of-service, spam or social engineering.
- Give us reasonable time to fix the issue before you publish, normally 90 days. We'll agree a date with you.

If you're not sure whether something is covered, ask us at [security@yorvolabs.com](mailto:security@yorvolabs.com) before you test.

## Supported versions

Security fixes go into the latest minor version. Update to it.

| Version | Supported |
|---|---|
| 1.5.x | Yes |
| < 1.5 | No |

Core (`yorvolabs/canary`) and the Shopware plugin (`yorvolabs/canary-bridge-shopware`) are released together with the same version number, so this table covers both.
