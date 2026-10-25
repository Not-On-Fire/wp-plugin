<?php
/**
 * What this site runs on: PHP and its extensions, the libraries they are
 * built against, the ini settings that matter for security, the operating
 * system, web server and database. The dashboard shows it, so the owner can
 * tell whether a newly published vulnerability concerns this site.
 *
 * Collected only when the dashboard polls the signed monitoring endpoint,
 * never on a visitor's request, and only from what PHP already holds in
 * memory: no phpinfo(), no output buffering, no network, and one small file
 * read for the operating system's name. Paths, host names, environment
 * variables and the database connection are never part of it.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-notonfire-config.php';

if ( ! class_exists( 'NotOnFire_Runtime', false ) ) {
    final class NotOnFire_Runtime {

        const OS_RELEASE_FILE = '/etc/os-release';

        /**
         * The ini settings reported as they are. open_basedir is reported
         * only as whether it is set, because its value is a list of paths.
         */
        const INI_SETTINGS = [
            'memory_limit',
            'max_execution_time',
            'upload_max_filesize',
            'post_max_size',
            'display_errors',
            'expose_php',
            'allow_url_fopen',
            'allow_url_include',
            'disable_functions',
            'open_basedir_set',
            'date.timezone',
            'session.cookie_secure',
            'opcache.validate_timestamps',
        ];

        /**
         * Everything the dashboard's Environment view shows. A value that
         * cannot be determined here is null; the keys are always the same.
         */
        public static function snapshot() {
            return [
                'runtime' => self::runtime(),
                'os' => self::os(),
                'server' => [ 'software' => self::server_software() ],
                'database' => self::database(),
                'framework' => [ 'name' => 'wordpress', 'version' => self::wordpress_version() ],
                'libraries' => self::libraries(),
                'extensions' => self::extensions(),
                'ini' => self::ini(),
                'package' => [ 'name' => 'wp-notonfire', 'version' => NotOnFire_Config::VERSION ],
            ];
        }

        /**
         * The kernel release, or null where the host has disabled
         * php_uname(). Never the node name, which is the host name.
         */
        public static function kernel() {
            return function_exists( 'php_uname' ) ? self::text( php_uname( 'r' ) ) : null;
        }

        private static function runtime() {
            $opcache_enabled = extension_loaded( 'Zend OPcache' ) && self::is_truthy( self::ini_value( 'opcache.enable' ) );
            $jit = strtolower( trim( (string) self::ini_value( 'opcache.jit' ) ) );
            $jit_buffer_size = trim( (string) self::ini_value( 'opcache.jit_buffer_size' ) );

            return [
                'name' => 'php',
                'version' => PHP_VERSION,
                'sapi' => PHP_SAPI,
                'zend_version' => self::text( zend_version() ),
                'thread_safe' => (bool) PHP_ZTS,
                'int_size' => PHP_INT_SIZE,
                'opcache_enabled' => $opcache_enabled,
                'jit_enabled' => $opcache_enabled
                    && ! in_array( $jit, [ '', '0', 'off', 'disable' ], true )
                    && ! in_array( $jit_buffer_size, [ '', '0' ], true ),
            ];
        }

        private static function os() {
            return [
                'family' => PHP_OS_FAMILY,
                'name' => self::os_name(),
                'kernel' => self::kernel(),
                'machine' => function_exists( 'php_uname' ) ? self::text( php_uname( 'm' ) ) : null,
            ];
        }

        /**
         * PRETTY_NAME from /etc/os-release, such as "Ubuntu 24.04.1 LTS".
         *
         * Under an open_basedir that does not cover the file, is_readable()
         * itself would warn on every poll, so the file is only looked at when
         * open_basedir is unset or lists a directory it lies in.
         */
        private static function os_name() {
            if ( ! self::open_basedir_allows( self::OS_RELEASE_FILE ) || ! is_readable( self::OS_RELEASE_FILE ) ) {
                return null;
            }

            $contents = file_get_contents( self::OS_RELEASE_FILE, false, null, 0, 8192 );
            if ( ! is_string( $contents ) || ! preg_match( '/^PRETTY_NAME=(.*)$/m', $contents, $matches ) ) {
                return null;
            }

            return self::text( trim( trim( $matches[1] ), '"\'' ) );
        }

        private static function open_basedir_allows( $path ) {
            $open_basedir = (string) self::ini_value( 'open_basedir' );
            if ( '' === $open_basedir ) {
                return true;
            }

            foreach ( explode( PATH_SEPARATOR, $open_basedir ) as $directory ) {
                $directory = rtrim( trim( $directory ), '/' ) . '/';
                if ( '/' === $directory || 0 === strpos( $path, $directory ) ) {
                    return true;
                }
            }

            return false;
        }

        /**
         * The web server's own name and version, as it announces itself.
         * Nothing else is read from $_SERVER.
         */
        private static function server_software() {
            if ( ! isset( $_SERVER['SERVER_SOFTWARE'] ) || ! is_string( $_SERVER['SERVER_SOFTWARE'] ) ) {
                return null;
            }

            return self::text( sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) );
        }

        /**
         * The database server's product and version, read from the
         * connection WordPress already has. MariaDB announces itself with
         * "MariaDB" in the version string, and older client libraries hand
         * it over behind the "5.5.5-" prefix MariaDB sends for replication
         * compatibility.
         */
        private static function database() {
            global $wpdb;

            $unknown = [ 'software' => null, 'version' => null ];

            if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'db_server_info' ) ) {
                return $unknown;
            }

            $server_info = $wpdb->db_server_info();
            if ( ! is_string( $server_info ) || '' === trim( $server_info ) ) {
                return $unknown;
            }

            $server_info = preg_replace( '/^5\.5\.5-/', '', trim( $server_info ) );
            $server_info = is_string( $server_info ) ? $server_info : '';

            if ( preg_match( '/^\d+(?:\.\d+)+/', $server_info, $matches ) ) {
                $version = $matches[0];
            } else {
                $version = method_exists( $wpdb, 'db_version' ) ? (string) $wpdb->db_version() : '';
            }

            return [
                'software' => false !== stripos( $server_info, 'MariaDB' ) ? 'MariaDB' : 'MySQL',
                'version' => self::text( $version ),
            ];
        }

        private static function wordpress_version() {
            global $wp_version;

            return is_string( $wp_version ) ? self::text( $wp_version ) : null;
        }

        /**
         * The versions of the libraries PHP is linked against, read from the
         * constants and functions the extensions provide when they are
         * loaded.
         */
        private static function libraries() {
            $curl = function_exists( 'curl_version' ) ? curl_version() : false;

            return [
                'openssl' => defined( 'OPENSSL_VERSION_TEXT' ) ? self::text( OPENSSL_VERSION_TEXT ) : null,
                'curl' => is_array( $curl ) && isset( $curl['version'] ) ? self::text( $curl['version'] ) : null,
                'curl_ssl' => is_array( $curl ) && isset( $curl['ssl_version'] ) ? self::text( $curl['ssl_version'] ) : null,
                'libxml' => defined( 'LIBXML_DOTTED_VERSION' ) ? self::text( LIBXML_DOTTED_VERSION ) : null,
                'pcre' => defined( 'PCRE_VERSION' ) ? self::text( PCRE_VERSION ) : null,
                'icu' => defined( 'INTL_ICU_VERSION' ) ? self::text( INTL_ICU_VERSION ) : null,
                'sqlite' => self::sqlite_version(),
                'gd' => defined( 'GD_VERSION' ) ? self::text( GD_VERSION ) : null,
                'imagick' => self::imagick_version(),
            ];
        }

        private static function sqlite_version() {
            if ( ! class_exists( 'SQLite3', false ) ) {
                return null;
            }

            $version = SQLite3::version();

            return isset( $version['versionString'] ) ? self::text( $version['versionString'] ) : null;
        }

        /**
         * ImageMagick's version string ends in a build number and the
         * project's URL, which say nothing about the version and are left
         * off.
         */
        private static function imagick_version() {
            if ( ! class_exists( 'Imagick', false ) ) {
                return null;
            }

            $version = Imagick::getVersion();
            if ( ! isset( $version['versionString'] ) || ! is_string( $version['versionString'] ) ) {
                return null;
            }

            $version = preg_replace( '~\s+https?://\S+$~', '', trim( $version['versionString'] ) );
            $version = is_string( $version ) ? preg_replace( '/\s+\d+$/', '', $version ) : null;

            return is_string( $version ) ? self::text( $version ) : null;
        }

        /**
         * Every loaded extension, Zend extensions such as OPcache included,
         * with the version it reports, sorted by name.
         */
        private static function extensions() {
            $extensions = [];

            foreach ( array_merge( get_loaded_extensions(), get_loaded_extensions( true ) ) as $name ) {
                $version = phpversion( $name );
                $extensions[ (string) $name ] = is_string( $version ) ? self::text( $version ) : null;
            }

            ksort( $extensions, SORT_STRING | SORT_FLAG_CASE );

            return $extensions;
        }

        private static function ini() {
            $settings = [];

            foreach ( self::INI_SETTINGS as $name ) {
                if ( 'open_basedir_set' === $name ) {
                    $settings[ $name ] = '' !== (string) self::ini_value( 'open_basedir' );

                    continue;
                }

                $value = self::ini_value( $name );
                $settings[ $name ] = is_string( $value ) ? $value : null;
            }

            return $settings;
        }

        /**
         * The setting's current value, or false when PHP does not know it,
         * as ini_get() itself answers.
         */
        private static function ini_value( $name ) {
            return function_exists( 'ini_get' ) ? ini_get( $name ) : false;
        }

        private static function is_truthy( $value ) {
            return is_string( $value ) && filter_var( $value, FILTER_VALIDATE_BOOLEAN );
        }

        /**
         * A single line of at most 200 characters, or null when nothing is
         * left of it.
         */
        private static function text( $value ) {
            if ( ! is_scalar( $value ) ) {
                return null;
            }

            $value = preg_replace( '/[\x00-\x1F\x7F]+/', ' ', (string) $value );
            $value = is_string( $value ) ? trim( $value ) : '';

            return '' === $value ? null : substr( $value, 0, 200 );
        }
    }
}
