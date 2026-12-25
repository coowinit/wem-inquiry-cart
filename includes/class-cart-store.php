<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Stores only product IDs and quantities. Product names/images come from WordPress. */
final class WEM_IC_Cart_Store {
    const COOKIE = 'wem_ic_cart';
    const TTL    = 604800; // 7 days since latest cart mutation.
    const MAX_LINES = 20;
    const MAX_QTY   = 9999;

    private static $issued_token = null;

    private static function valid_token( $token ) {
        return is_string( $token ) && (bool) preg_match( '/^[a-f0-9]{64}$/D', $token );
    }

    private static function token( $create = false ) {
        if ( self::$issued_token ) { return self::$issued_token; }
        $token = isset( $_COOKIE[ self::COOKIE ] ) ? wp_unslash( $_COOKIE[ self::COOKIE ] ) : '';
        if ( self::valid_token( $token ) ) { return $token; }
        if ( ! $create ) { return ''; }

        $token = bin2hex( random_bytes( 32 ) );
        self::$issued_token = $token;
        if ( ! headers_sent() ) {
            setcookie( self::COOKIE, $token, array(
                'expires'  => time() + self::TTL,
                'path'     => ( defined( 'COOKIEPATH' ) && COOKIEPATH ) ? COOKIEPATH : '/',
                'secure'   => is_ssl(),
                'httponly' => true,
                'samesite' => 'Lax',
            ) );
        }
        return $token;
    }

    private static function key( $token ) {
        return 'wem_ic_' . hash_hmac( 'sha256', $token, wp_salt( 'auth' ) );
    }

    // Local candidate: all writers use the same per-cart DB lock. Do not use
    // persistent object-cache transients for conditional operations.
    private static function error() {
        return new WP_Error( 'cart_unavailable', __( 'Cart could not be updated. Please refresh and try again.', 'wem-inquiry-cart' ) );
    }

    private static function locked( $token, $callback ) {
        global $wpdb;
        if ( wp_using_ext_object_cache() || is_multisite() ) { return self::error(); }
        $lock = 'wic:' . substr( hash( 'sha256', $wpdb->options . '|' . self::key( $token ) ), 0, 60 );
        $old = $wpdb->suppress_errors( true );
        try {
            if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 3)', $lock ) ) ) { return self::error(); }
            try {
                return $callback( $lock );
            } finally {
                $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
            }
        } finally {
            $wpdb->suppress_errors( $old );
        }
    }

    // Read the authoritative DB rows, bypassing the request-local options cache.
    // Expired rows are not deleted by this read; WordPress's expiry cleanup remains applicable.
    private static function read( $token ) {
        global $wpdb;
        $key = self::key( $token );
        $old = $wpdb->suppress_errors( true );
        try {
            $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT v.option_value AS value, t.option_value AS expires FROM {$wpdb->options} v
             LEFT JOIN {$wpdb->options} t ON t.option_name = %s WHERE v.option_name = %s",
            '_transient_timeout_' . $key, '_transient_' . $key
            ), ARRAY_A );
            if ( $wpdb->last_error ) { return self::error(); }
        } finally {
            $wpdb->suppress_errors( $old );
        }
        if ( ! $row ) { return array( 'items' => array(), 'revision' => '', 'raw' => null, 'expires' => null ); }
        $raw = (string) $row['value'];
        $expires = isset( $row['expires'] ) ? (string) $row['expires'] : null;
        $state = array( 'items' => array(), 'revision' => '', 'raw' => $raw, 'expires' => $expires );
        if ( ! is_string( $expires ) || ! ctype_digit( $expires ) || (int) $expires <= time() ) { return $state; }
        $value = maybe_unserialize( $raw );
        if ( ! is_array( $value ) ) { return self::error(); }
        if ( isset( $value['revision'], $value['items'] ) ) {
            if ( ! is_string( $value['revision'] ) || ! preg_match( '/^[a-f0-9]{64}$/D', $value['revision'] ) || ! is_array( $value['items'] ) ) { return self::error(); }
            $state['items'] = $value['items'];
            $state['revision'] = $value['revision'];
        } else {
            // Existing v1.0.0 cart is the legacy ID => quantity map. Bind its
            // initial revision to this cart identity; all subsequent writes rotate it.
            $state['items'] = $value;
            $state['revision'] = hash_hmac( 'sha256', 'legacy|' . $token . '|' . $raw . '|' . $expires, wp_salt( 'auth' ) );
        }
        return $state;
    }

    public static function snapshot() {
        if ( wp_using_ext_object_cache() || is_multisite() ) { return self::error(); }
        $token = self::token();
        if ( ! $token ) { return array( 'items' => array(), 'revision' => '' ); }
        $state = self::read( $token );
        if ( is_wp_error( $state ) ) { return $state; }
        return array( 'items' => $state['items'], 'revision' => $state['revision'] );
    }

    public static function get() {
        // Preserve the read API shape, including for existing form integrations.
        $state = self::snapshot();
        return is_wp_error( $state ) ? array() : $state['items'];
    }

    private static function invalidate_cache( $key ) {
        wp_cache_delete( '_transient_' . $key, 'options' );
        wp_cache_delete( '_transient_timeout_' . $key, 'options' );
        wp_cache_delete( 'notoptions', 'options' );
    }

    private static function save( $token, $lock, $before, $cart ) {
        global $wpdb;
        $key = self::key( $token );
        $value = maybe_serialize( array( 'revision' => bin2hex( random_bytes( 32 ) ), 'items' => $cart ) );
        $expires = (string) ( time() + self::TTL );
        $old = $wpdb->suppress_errors( true );
        try {
            if ( null === $before['raw'] ) {
                // Insert only while owning the lock; never overwrite a competing value.
                // Timeout may already exist after prior WP cleanup.
                $result = $wpdb->query( $wpdb->prepare(
                    "INSERT INTO {$wpdb->options} (option_name, option_value, autoload)
                     SELECT %s,%s,'no' WHERE IS_USED_LOCK(%s) = CONNECTION_ID()
                     ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
                    '_transient_timeout_' . $key, $expires, $lock
                ) );
                if ( false === $result ) { return self::error(); }
                $result = $wpdb->query( $wpdb->prepare(
                    "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload)
                     SELECT %s,%s,'no' WHERE IS_USED_LOCK(%s) = CONNECTION_ID()",
                    '_transient_' . $key, $value, $lock
                ) );
                if ( 1 !== $result ) { return self::error(); }
            } else {
                // Single atomic compare-and-swap of value AND timeout. Binary
                // equality avoids collation aliases. A lost/reconnected lock
                // or a concurrently changed value cannot authorize a write.
                if ( null === $before['expires'] ) { return self::error(); }
                $result = $wpdb->query( $wpdb->prepare(
                    "UPDATE {$wpdb->options} v JOIN {$wpdb->options} t ON t.option_name = %s
                     SET v.option_value = %s, t.option_value = %s
                     WHERE v.option_name = %s AND BINARY v.option_value = BINARY %s
                     AND BINARY t.option_value = BINARY %s AND IS_USED_LOCK(%s) = CONNECTION_ID()",
                    '_transient_timeout_' . $key, $value, $expires, '_transient_' . $key,
                    $before['raw'], $before['expires'], $lock
                ) );
                if ( ! is_int( $result ) || $result < 1 ) { return self::error(); }
            }
            self::invalidate_cache( $key );
            if ( ! headers_sent() ) {
                setcookie( self::COOKIE, $token, array(
                    'expires' => time() + self::TTL,
                    'path' => ( defined( 'COOKIEPATH' ) && COOKIEPATH ) ? COOKIEPATH : '/',
                    'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax',
                ) );
            }
            return true;
        } finally {
            $wpdb->suppress_errors( $old );
        }
    }

    private static function change( $create, $operation ) {
        $token = self::token( $create );
        if ( ! $token ) { return self::error(); }
        return self::locked( $token, function ( $lock ) use ( $token, $operation ) {
            $before = self::read( $token );
            if ( is_wp_error( $before ) ) { return $before; }
            $next = $operation( $before );
            if ( is_wp_error( $next ) || false === $next ) { return $next; }
            return self::save( $token, $lock, $before, $next );
        } );
    }

    public static function allowed_post( $id ) {
        $post = get_post( $id );
        $type = WEM_IC_Plugin::option( 'post_type' );
        return $post && $post->post_status === 'publish' && $post->post_type === $type
            && '' === $post->post_password && is_post_publicly_viewable( $post );
    }

    // Used by the shortcode, AJAX and direct callers. Never coerce a fraction or sign.
    public static function valid_quantity( $qty ) {
        return ( is_int( $qty ) || is_string( $qty ) )
            && preg_match( '/^[1-9][0-9]*$/D', (string) $qty ) && (int) $qty <= self::MAX_QTY;
    }

    private static function quantity_error() {
        return new WP_Error( 'invalid_quantity', sprintf( __( 'Enter a quantity from 1 to %d. Your cart was not changed.', 'wem-inquiry-cart' ), self::MAX_QTY ) );
    }

    public static function add( $id, $qty ) {
        if ( ! self::allowed_post( $id ) ) {
            return new WP_Error( 'invalid_product', __( 'This product is not available.', 'wem-inquiry-cart' ) );
        }
        if ( ! self::valid_quantity( $qty ) ) { return self::quantity_error(); }
        $qty = (int) $qty;
        return self::change( true, function ( $before ) use ( $id, $qty ) {
            $cart = $before['items'];
            if ( ! isset( $cart[ $id ] ) && count( $cart ) >= self::MAX_LINES ) {
                return new WP_Error( 'cart_limit', sprintf( __( 'You can add up to %d different products.', 'wem-inquiry-cart' ), self::MAX_LINES ) );
            }
            $total = (int) ( $cart[ $id ] ?? 0 ) + $qty;
            if ( $total > self::MAX_QTY ) { return self::quantity_error(); }
            $cart[ $id ] = $total;
            return $cart;
        } );
    }

    public static function update( $id, $qty ) {
        if ( ! self::valid_quantity( $qty ) ) { return self::quantity_error(); }
        $qty = (int) $qty;
        if ( ! self::allowed_post( $id ) ) {
            return new WP_Error( 'invalid_product', __( 'This product is not available.', 'wem-inquiry-cart' ) );
        }
        return self::change( false, function ( $before ) use ( $id, $qty ) {
            $cart = $before['items'];
            if ( ! isset( $cart[ $id ] ) ) {
                return new WP_Error( 'missing_product', __( 'This product is not in your cart.', 'wem-inquiry-cart' ) );
            }
            $cart[ $id ] = $qty;
            return $cart;
        } );
    }

    public static function remove( $id ) {
        return self::change( false, function ( $before ) use ( $id ) {
            $cart = $before['items'];
            unset( $cart[ $id ] );
            return $cart;
        } );
    }

    public static function clear() {
        if ( ! self::token() ) { return true; }
        return self::change( false, function ( $before ) { return array(); } );
    }

    // Bound to one exact server-owned cart revision; false means keep the cart.
    // This is deliberately NOT exposed as an unauthenticated AJAX action.
    public static function clear_if_revision( $revision ) {
        if ( ! is_string( $revision ) || ! preg_match( '/^[a-f0-9]{64}$/D', $revision ) || ! self::token() ) { return false; }
        return self::change( false, function ( $before ) use ( $revision ) {
            if ( ! $before['items'] || ! hash_equals( $before['revision'], $revision ) ) { return false; }
            return array();
        } );
    }

    public static function items( $cart = null ) {
        $items = array();
        foreach ( ( $cart ?? self::get() ) as $id => $qty ) {
            $id  = absint( $id );
            $qty = absint( $qty );
            if ( ! $id || ! $qty || ! self::allowed_post( $id ) ) { continue; }
            $image = get_post_meta( $id, WEM_IC_Plugin::option( 'image_meta' ), true );
            $image = is_string( $image ) ? $image : '';
            if ( ! $image ) { $image = get_the_post_thumbnail_url( $id, 'thumbnail' ); }
            $items[] = array(
                'product_id' => $id,
                'name'       => get_the_title( $id ),
                'quantity'   => min( self::MAX_QTY, $qty ),
                'url'        => get_permalink( $id ),
                'image'      => $image ? esc_url_raw( $image ) : '',
            );
        }
        return $items;
    }

    public static function count() {
        return array_sum( array_column( self::items(), 'quantity' ) );
    }
}

/** Public integration API for existing contact-form handlers. */
function wem_ic_get_cart_items() {
    return WEM_IC_Cart_Store::items();
}

/** Call only AFTER the site's own form processing succeeds. */
function wem_ic_clear_cart() {
    return WEM_IC_Cart_Store::clear();
}
