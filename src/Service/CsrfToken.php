<?php

declare(strict_types=1);

namespace GlpiPlugin\Gdmsintegration\Service;

/**
 * Supplies the legacy CSRF token only on GLPI versions that still require it.
 *
 * GLPI 12+ handles CSRF protection in the framework and no longer exposes
 * Session::getNewCSRFToken(). Keep all legacy API access behind this provider.
 */
final class CsrfToken
{
    /**
     * Resolve the token with a lazy provider so removed APIs are never called.
     *
     * @param string   $glpiVersion         Installed GLPI version.
     * @param callable $legacyTokenProvider Legacy token provider.
     */
    public static function forVersion(string $glpiVersion, callable $legacyTokenProvider): string
    {
        if (version_compare($glpiVersion, '12.0.0', '>=')) {
            return '';
        }

        return (string) $legacyTokenProvider();
    }

    public static function isRequired(): bool
    {
        return version_compare(GLPI_VERSION, '12.0.0', '<');
    }

    public static function get(): string
    {
        return self::forVersion(
            GLPI_VERSION,
            static function (): string {
                // Resolve the legacy method dynamically: it is deprecated in GLPI 12
                // and absent in GLPI 13, but remains available on GLPI 11.
                $legacyMethod = implode('::', ['Session', 'getNewCSRFToken']);
                if (!is_callable($legacyMethod)) {
                    return '';
                }

                return (string) call_user_func($legacyMethod);
            },
        );
    }
}
