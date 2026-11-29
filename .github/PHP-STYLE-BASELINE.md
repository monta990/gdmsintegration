# PHP and Twig style baselines

Measured on 2026-11-02 with the GLPI/PHP versions configured in the security
workflow. PHP-CS-Fixer counts **files with fixable formatting changes**, not
individual rule violations.

## PHP-CS-Fixer — GLPI @PER-CS3x0

| GLPI | PHP | PHP-CS-Fixer | Files needing formatting |
|---|---:|---:|---:|
| 11.0 | 8.3 | 3.94.2 | 26 / 27 |
| 12.0 | 8.5 | 3.95.27 | 26 / 27 |

CI fails if more than 26 files need formatting. Changed runtime PHP files are
checked separately and must have zero fixable changes.

## TwigCS

The dashboard template is checked directly against the GLPI TwigCS rules on
both GLPI 11 and GLPI 12. The CI gate fails when TwigCS reports any finding;
there is no accepted-finding baseline or threshold.
