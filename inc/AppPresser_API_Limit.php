<?php
defined( 'ABSPATH' ) || exit;
class AppPresser_API_Limit {

	private static $limit = 30;

	private static function get_user_route( $request ) {
		// Use the resolved REST route, including for subdirectory and plain-permalink sites.
		return strtolower( trim( $request->get_route(), '/' ) );
	}

	private static function get_rate_limited_data( $user_ip ) {
		return get_transient( $user_ip . 'limited_data' );
	}

	private static function save_rate_limited_data( $user_ip, $current_minute ) {
		$rate_limit_data = array(
			'minute'   => $current_minute,
			'requests' => 1,
		);
		set_transient( $user_ip . 'limited_data', $rate_limit_data, 60 );
	}

	private static function update_rate_limited_data( $user_ip, $current_minute, $rate_limit_data ) {
		$rate_limit_data['minute']    = $current_minute;
		$rate_limit_data['requests'] += 1;
		set_transient( $user_ip . 'limited_data', $rate_limit_data, 60 );
	}

	private static function request_param( $request, $key ) {
		if ( is_object( $request ) && method_exists( $request, 'get_param' ) ) {
			return $request->get_param( $key );
		}
		if ( is_array( $request ) && array_key_exists( $key, $request ) ) {
			return $request[ $key ];
		}
		if ( $request instanceof ArrayAccess && isset( $request[ $key ] ) ) {
			return $request[ $key ];
		}
		return null;
	}

	private static function is_email_sending_route( $current_route, $request ) {
		if ( 'appp/v1/verify-resend' === $current_route ) {
			return true;
		}
		if ( 'appp/v1/reset-password' === $current_route ) {
			$code     = self::request_param( $request, 'code' );
			$password = self::request_param( $request, 'password' );
			if ( AppPresser_WPAPI_Mods::is_password_reset_completion( $code, $password ) ) {
				return false;
			}
			return true;
		}
		return false;
	}

	public static function appresser_api_limit( $result, $server, $request ) {
		if ( null !== $result ) {
			return $result;
		}
		$user_ip                = self::client_ip();
		$requests_per_minute    = apply_filters( 'limited_requests_per_minute', self::$limit );
		$current_route          = self::get_user_route( $request );
		$default_limited_routes = array(
			'appp/v1/reset-password',
			'appp/v1/login',
			'appp/v1/verify-resend',
			'appp/v1/register',
			'appp/v1/verify',
			'appp/v2/in-app-purchase-register',
			'appp/v2/in-app-purchase-create-user',
		);
		$limited_routes         = apply_filters( 'appresser_limited_routes', $default_limited_routes );
		if ( in_array( $current_route, $limited_routes, true ) ) {
			if ( self::is_email_sending_route( $current_route, $request ) ) {
				$email_limit = (int) apply_filters( 'appp_email_requests_per_minute', 5, $current_route, $request );
				if ( $email_limit > 0 ) {
					if ( (int) $requests_per_minute > 0 ) {
						$requests_per_minute = min( (int) $requests_per_minute, $email_limit );
					} else {
						$requests_per_minute = $email_limit;
					}
				}
			}
			$user_ip = 'appp_rl_' . md5( $user_ip . '|' . $current_route ) . '_';
			$rate_limit_data = self::get_rate_limited_data( $user_ip );
			$current_minute  = floor( time() / 60 );
			if ( $rate_limit_data ) {
				if ( $rate_limit_data['minute'] === $current_minute ) {
					if ( $rate_limit_data['requests'] >= $requests_per_minute ) {
						$response = array(
							'message' => __( 'Too Many Requests.', 'apppresser' ),
						);
						return new WP_REST_Response( array( 'success' => false, 'data' => $response ), 429 );
					} else {
						self::update_rate_limited_data( $user_ip, $current_minute, $rate_limit_data );
					}
				} else {
					self::save_rate_limited_data( $user_ip, $current_minute );
				}
			} else {
				self::save_rate_limited_data( $user_ip, $current_minute );
			}
		}
		return $result;
	}

	private static function client_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : '';
		return (string) apply_filters( 'appp_security_client_ip', $ip );
	}
}
add_filter( 'rest_pre_dispatch', array( 'AppPresser_API_Limit', 'appresser_api_limit' ), 10, 3 );
