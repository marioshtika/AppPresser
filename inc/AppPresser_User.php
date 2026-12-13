<?php
defined( 'ABSPATH' ) || exit;

use Tmeister\Firebase\JWT\JWT;

class AppPresser_User {

	/**
	 * Returns the login response for the given user
	 */
	public static function getLoginResponse( $user ) {
		// Used for setting auth cookie on iframe pages. See AppPresser_Theme_Switcher->maybe_set_auth()
		$cookie_auth = self::doCookieAuth( $user->ID );

		$data = array(
			'message'        => apply_filters( 'appp_login_success', sprintf( __( 'Welcome back %s!', 'apppresser' ), $user->display_name ), $user->ID ),
			'fullname'       => $user->display_name,
			'firstname'      => $user->first_name,
			'lastname'       => $user->last_name,
			'username'       => $user->user_login,
			'email'          => $user->user_email,
			'avatar'         => get_avatar_url( $user->ID ),
			'cookie_auth'    => $cookie_auth,
			'login_redirect' => AppPresser_WPAPI_Mods::get_login_redirect(), // v3 only
			'success'        => true,
			'user_id'        => $user->ID,
		);

		if ( $token = self::generateToken( $user ) ) {
			$data['access_token'] = $token;
		}

		$data = apply_filters( 'appp_login_data', $data, $user->ID );

		$retval = rest_ensure_response( $data );

		return $retval;
	}

	const COOKIE_AUTH_META = 'app_cookie_auth_tokens';

	/*
	 * Encrypts string for later decoding
	 */
	private static function doCookieAuth( $userId ) {
		$userId = (int) $userId;
		$token  = '1.' . $userId . '.' . wp_generate_password( 40, false, false );

		$tokens = get_user_meta( $userId, self::COOKIE_AUTH_META, true );
		$tokens = is_array( $tokens ) ? $tokens : array();
		$now    = time();
		foreach ( $tokens as $hash => $expires ) {
			if ( (int) $expires < $now ) {
				unset( $tokens[ $hash ] );
			}
		}
		$tokens[ hash( 'sha256', $token ) ] = $now + (int) apply_filters( 'appp_cookie_auth_ttl', 60 * DAY_IN_SECONDS, $userId );
		$tokens = array_slice( $tokens, -(int) apply_filters( 'appp_cookie_auth_max_tokens', 5, $userId ), null, true );
		update_user_meta( $userId, self::COOKIE_AUTH_META, $tokens );

		delete_user_meta( $userId, 'app_cookie_auth' );

		return $token;
	}

	public static function consume_cookie_auth( $value ) {
		$value = is_string( $value ) ? trim( $value ) : '';
		if ( '' === $value || strlen( $value ) > 200 ) {
			return 0;
		}

		if ( preg_match( '/^1\.(\d+)\.([A-Za-z0-9]{40})$/', $value, $m ) ) {
			$user_id = (int) $m[1];
			$tokens  = get_user_meta( $user_id, self::COOKIE_AUTH_META, true );
			$hash    = hash( 'sha256', $value );
			if ( is_array( $tokens ) ) {
				foreach ( $tokens as $stored => $expires ) {
					if ( hash_equals( (string) $stored, $hash ) ) {
						unset( $tokens[ $stored ] );
						update_user_meta( $user_id, self::COOKIE_AUTH_META, $tokens );
						return ( (int) $expires >= time() && get_user_by( 'id', $user_id ) ) ? $user_id : 0;
					}
				}
			}
			return 0;
		}

		if ( ! self::legacy_window_open( 'cookie_auth', self::LEGACY_COOKIE_AUTH_WINDOW ) || ! function_exists( 'openssl_decrypt' ) ) {
			return 0;
		}
		$user_id = (int) openssl_decrypt( $value, 'AES-128-CBC', substr( AUTH_KEY, 2, 5 ), 0, substr( AUTH_KEY, 0, 16 ) );
		if ( $user_id <= 0 || ! get_user_by( 'id', $user_id ) ) {
			return 0;
		}
		$meta = get_user_meta( $user_id, 'app_cookie_auth', true );
		if ( is_string( $meta ) && '' !== $meta && hash_equals( $meta, $value ) ) {
			delete_user_meta( $user_id, 'app_cookie_auth' );
			return $user_id;
		}
		return 0;
	}

	private static function generateToken( $user ) {
		$secretKey = defined( 'JWT_AUTH_SECRET_KEY' ) ? JWT_AUTH_SECRET_KEY : false;
		$issuedAt  = time();
		$notBefore = apply_filters( 'jwt_auth_not_before', $issuedAt, $issuedAt );
		$expire    = apply_filters( 'jwt_auth_expire', $issuedAt + ( DAY_IN_SECONDS * 60 ), $issuedAt );

		$token = array(
			'iss'  => get_bloginfo( 'url' ),
			'iat'  => $issuedAt,
			'nbf'  => $notBefore,
			'exp'  => $expire,
			'data' => array(
				'user' => array(
					'id' => $user->data->ID,
				),
			),
		);

		if ( class_exists( 'Jwt_Auth' ) ) {
			return JWT::encode(
				apply_filters( 'jwt_auth_token_before_sign', $token, $user ),
				$secretKey,
				apply_filters( 'jwt_auth_algorithm', 'HS256' )
			);
		} else {
			return null;
		}
	}

	const UPGRADE_OPTION = 'appp_security_521_upgraded_at';

	const LEGACY_CODE_WINDOW = DAY_IN_SECONDS;

	const LEGACY_COOKIE_AUTH_WINDOW = WEEK_IN_SECONDS;

	public static function record_upgrade_time() {
		if ( ! get_option( self::UPGRADE_OPTION ) ) {
			add_option( self::UPGRADE_OPTION, time(), '', false );
		}
	}

	private static function upgrade_time() {
		$t = (int) get_option( self::UPGRADE_OPTION, 0 );
		return $t ? $t : time();
	}

	public static function legacy_window_open( $what, $seconds ) {
		$seconds = (int) apply_filters( 'appp_security_legacy_window', $seconds, $what );
		return ( time() - self::upgrade_time() ) <= $seconds;
	}
}
add_action( 'init', array( 'AppPresser_User', 'record_upgrade_time' ), 1 );
