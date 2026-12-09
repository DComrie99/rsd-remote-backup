<?php
defined( 'ABSPATH' ) || exit;

/**
 * Site-behaviour switches the CRM can read and change remotely, via
 * GET/POST /wp-json/rsd-rb/v1/settings.
 *
 * Deliberately a small registry rather than one endpoint per switch: a new
 * setting is one entry in DEFINITIONS (plus whatever hooks act on it), and
 * the REST endpoint, /server-stats reporting and validation pick it up with
 * no further changes.
 *
 * These are NOT the backup/provider settings in RSD_RB_Settings — those stay
 * wp-admin-only. Only switches that are safe to flip remotely belong here.
 */
class RSD_RB_Site_Settings {

    /**
     * key => definition. 'type' is currently always 'bool'; extend validate()
     * when another type is needed.
     */
    const DEFINITIONS = array(
        'send_update_success_emails' => array(
            'option'      => 'rsd_rb_send_update_success_emails',
            'type'        => 'bool',
            'default'     => false,
            'description' => 'Send WordPress\'s "update succeeded" emails for automatic core, plugin and theme updates. When false, only emails about failed updates are sent.',
        ),
    );

    // -------------------------------------------------------------------------
    // Hooks

    public static function register_hooks(): void {
        add_filter( 'auto_core_update_send_email',   array( __CLASS__, 'filter_core_update_email' ), 10, 2 );
        add_filter( 'auto_plugin_update_send_email', array( __CLASS__, 'filter_plugin_theme_update_email' ), 10, 2 );
        add_filter( 'auto_theme_update_send_email',  array( __CLASS__, 'filter_plugin_theme_update_email' ), 10, 2 );
    }

    /**
     * Core: $type is 'success', 'fail', 'critical' or 'manual'. Only 'success'
     * is ever suppressed.
     *
     * @param bool   $send
     * @param string $type
     * @return bool
     */
    public static function filter_core_update_email( $send, $type ) {
        if ( 'success' === $type && ! self::get( 'send_update_success_emails' ) ) {
            return false;
        }
        return $send;
    }

    /**
     * Plugins/themes: one email covers the whole batch. Keep it whenever any
     * item failed (result is a WP_Error, false or null) so failures still
     * arrive; suppress it only when every item succeeded.
     *
     * @param bool  $send
     * @param array $update_results
     * @return bool
     */
    public static function filter_plugin_theme_update_email( $send, $update_results ) {
        if ( self::get( 'send_update_success_emails' ) ) {
            return $send;
        }
        foreach ( (array) $update_results as $update ) {
            if ( ! is_object( $update ) || true !== ( $update->result ?? null ) ) {
                return $send;
            }
        }
        return false;
    }

    // -------------------------------------------------------------------------
    // Read / write

    /**
     * @return mixed The stored value, or the definition's default if never set.
     */
    public static function get( string $key ) {
        if ( ! isset( self::DEFINITIONS[ $key ] ) ) {
            return null;
        }
        $def    = self::DEFINITIONS[ $key ];
        $stored = get_option( $def['option'], null );
        if ( null === $stored ) {
            return $def['default'];
        }
        return self::cast( $def['type'], $stored );
    }

    /** @return array key => current value, for every defined setting. */
    public static function get_all(): array {
        $values = array();
        foreach ( array_keys( self::DEFINITIONS ) as $key ) {
            $values[ $key ] = self::get( $key );
        }
        return $values;
    }

    /** @return array key => {type, default, description}, for GET /settings. */
    public static function describe(): array {
        $out = array();
        foreach ( self::DEFINITIONS as $key => $def ) {
            $out[ $key ] = array(
                'type'        => $def['type'],
                'default'     => $def['default'],
                'description' => $def['description'],
            );
        }
        return $out;
    }

    /**
     * Validate every change first, then apply them all — a bad value for one
     * key never leaves the others half-applied.
     *
     * @param array $changes key => new value.
     * @return string[]|WP_Error Keys whose stored value actually changed, or an error.
     */
    public static function update( array $changes ) {
        if ( empty( $changes ) ) {
            return new WP_Error( 'rsd_rb_settings_empty', 'No settings were supplied.', array( 'status' => 400 ) );
        }

        $unknown = array_diff( array_keys( $changes ), array_keys( self::DEFINITIONS ) );
        if ( ! empty( $unknown ) ) {
            return new WP_Error(
                'rsd_rb_settings_unknown',
                'Unknown setting(s): ' . implode( ', ', $unknown ) . '.',
                array( 'status' => 400 )
            );
        }

        $validated = array();
        foreach ( $changes as $key => $value ) {
            $type = self::DEFINITIONS[ $key ]['type'];
            if ( ! self::is_valid( $type, $value ) ) {
                return new WP_Error(
                    'rsd_rb_settings_invalid',
                    sprintf( 'Setting "%s" must be a %s.', $key, $type ),
                    array( 'status' => 400 )
                );
            }
            $validated[ $key ] = self::cast( $type, $value );
        }

        $changed = array();
        foreach ( $validated as $key => $value ) {
            if ( self::get( $key ) === $value ) {
                continue;
            }
            // Bools are stored as 1/0 so a stored false is distinguishable from
            // "never set" (get_option() returns false for both otherwise).
            $stored = 'bool' === self::DEFINITIONS[ $key ]['type'] ? ( $value ? 1 : 0 ) : $value;
            update_option( self::DEFINITIONS[ $key ]['option'], $stored, false );
            $changed[] = $key;
            RSD_RB_Logger::info( sprintf( 'Site setting "%s" changed to %s via the CRM API.', $key, var_export( $value, true ) ) );
        }

        return $changed;
    }

    // -------------------------------------------------------------------------
    // Type helpers

    private static function is_valid( string $type, $value ): bool {
        switch ( $type ) {
            case 'bool':
                return rest_is_boolean( $value );
        }
        return false;
    }

    private static function cast( string $type, $value ) {
        switch ( $type ) {
            case 'bool':
                return rest_sanitize_boolean( $value );
        }
        return $value;
    }
}
