<?php
defined( 'ABSPATH' ) || exit;

class AppPresser_Security {

	const UPGRADE_OPTION = 'appp_security_521_upgraded_at';

	const LEGACY_CODE_WINDOW = DAY_IN_SECONDS;

	const LEGACY_COOKIE_AUTH_WINDOW = WEEK_IN_SECONDS;

	public static function init() {
		add_action( 'init', array( __CLASS__, 'record_upgrade_time' ), 1 );
		add_action( 'admin_notices', array( __CLASS__, 'admin_notice' ) );
	}

	public static function record_upgrade_time() {
		if ( ! get_option( self::UPGRADE_OPTION ) ) {
			add_option( self::UPGRADE_OPTION, time(), '', false );
		}
	}

	public static function upgrade_time() {
		$t = (int) get_option( self::UPGRADE_OPTION, 0 );
		return $t ? $t : time();
	}

	public static function legacy_window_open( $what, $seconds ) {
		$seconds = (int) apply_filters( 'appp_security_legacy_window', $seconds, $what );
		return ( time() - self::upgrade_time() ) <= $seconds;
	}

	public static function can_act_for_user( $user_id ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return false;
		}
		if ( get_current_user_id() === $user_id ) {
			return true;
		}
		return current_user_can( 'edit_user', $user_id );
	}

	public static function resolve_request_user( $requested_user_id, $check = 'user_id_mismatch' ) {
		$current   = get_current_user_id();
		$requested = (int) $requested_user_id;
		if ( $requested <= 0 ) {
			return $current;
		}
		if ( self::can_act_for_user( $requested ) ) {
			return $requested;
		}
		return new WP_Error( 'appp_forbidden_user', __( 'You can only do this for your own account.', 'apppresser' ), array( 'status' => 403 ) );
	}

	public static function hash_code( $code ) {
		return 'h1$' . hash_hmac( 'sha256', (string) $code, wp_salt( 'auth' ) );
	}

	public static function is_hashed_code( $value ) {
		return is_string( $value ) && 0 === strpos( $value, 'h1$' );
	}

	public static function safe_unserialize( $value ) {
		if ( ! is_string( $value ) || ! is_serialized( $value ) ) {
			return $value;
		}
		return @unserialize( trim( $value ), array( 'allowed_classes' => false ) ); // phpcs:ignore
	}

	public static function admin_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || false === strpos( (string) $screen->id, 'apppresser' ) ) {
			return;
		}
		$messages = array();
		if ( self::iap_webhook_password_missing() ) {
			$messages[] = esc_html__( 'In-app purchases: set a webhook password (Settings > In App Purchases) and the same password in your receipt validator (iaptic/Fovea). Until you do, purchase notifications are not verified.', 'apppresser' );
		}
		foreach ( $messages as $m ) {
			echo '<div class="notice notice-warning"><p><strong>AppPresser security:</strong> ' . $m . '</p></div>'; // phpcs:ignore -- escaped above
		}
	}

	public static function community_viewer( $request ) {
		$current = get_current_user_id();
		if ( $current ) {
			return array( (int) $current, true );
		}
		$posted = isset( $request['user_id'] ) ? (int) $request['user_id'] : 0;
		if ( $posted && ! empty( $request['token'] ) && class_exists( 'AP_JWT' ) ) {
			try {
				$jwt = new AP_JWT();
				if ( true === $jwt->validate_token( $request ) ) {
					return array( $posted, true );
				}
			} catch ( \Exception $e ) { // phpcs:ignore -- bad token = unverified.
				unset( $e );
			}
		}
		return array( $posted, false );
	}

	public static function can_view_activity( $activity, $request ) {
		if ( ! is_object( $activity ) ) {
			return false;
		}
		$group_id = 0;
		$private  = ! empty( $activity->hide_sitewide );
		if ( 'groups' === $activity->component && function_exists( 'groups_get_group' ) && ! empty( $activity->item_id ) ) {
			$group_id = (int) $activity->item_id;
			$group    = groups_get_group( $group_id );
			if ( empty( $group->id ) || 'public' !== $group->status ) {
				$private = true;
			}
		}
		if ( ! $private ) {
			return true;
		}
		list( $viewer, $verified ) = self::community_viewer( $request );
		if ( ! $viewer ) {
			return false;
		}
		if ( ! $verified ) {
			return false;
		}
		if ( $verified && user_can( $viewer, 'bp_moderate' ) ) {
			return true;
		}
		$ok = ( (int) $activity->user_id === $viewer ) || ( $group_id && function_exists( 'groups_is_user_member' ) && groups_is_user_member( $viewer, $group_id ) );
		return (bool) $ok;
	}

	public static function iap_webhook_password() {
		$pw = function_exists( 'appp_get_setting' ) ? appp_get_setting( 'iap_webhook_password' ) : '';
		if ( defined( 'APPP_IAP_WEBHOOK_PASSWORD' ) ) {
			$pw = APPP_IAP_WEBHOOK_PASSWORD;
		}
		return is_string( $pw ) ? $pw : '';
	}

	public static function iap_webhook_password_missing() {
		$iap_on = false;
		foreach ( array( 'ARMEMBER', 'MEMBERPRESS', 'LEARNDASH', 'PMP', 'RCP', 'WOOMP' ) as $k ) {
			if ( function_exists( 'apppresser_iap_get_option' ) && 'Yes' === apppresser_iap_get_option( 'IAP_' . $k . '_ACTIVE' ) ) {
				$iap_on = true;
				break;
			}
		}
		return $iap_on && '' === self::iap_webhook_password();
	}

	public static function client_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : '';
		return (string) apply_filters( 'appp_security_client_ip', $ip );
	}
}
AppPresser_Security::init();
