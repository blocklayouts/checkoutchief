<?php
/**
 * Masks customer contact details before they are sent to an AI provider.
 *
 * @package CheckoutChief
 */

namespace CheckoutChief;

defined( 'ABSPATH' ) || exit;

final class Privacy {

	public static function sharing_enabled(): bool {
		return (bool) Settings::get( 'share_contact_details' );
	}

	public static function email( ?string $email ): string {
		$email = (string) $email;
		if ( '' === $email || self::sharing_enabled() ) {
			return $email;
		}
		$at = strpos( $email, '@' );
		if ( false === $at ) {
			return '***';
		}
		return substr( $email, 0, 1 ) . '***' . substr( $email, $at );
	}

	public static function phone( ?string $phone ): string {
		$phone = (string) $phone;
		if ( '' === $phone || self::sharing_enabled() ) {
			return $phone;
		}
		$digits = preg_replace( '/\D+/', '', $phone );
		return '***' . substr( (string) $digits, -3 );
	}

	/**
	 * Address: full when sharing is on, otherwise only city, state and country.
	 */
	public static function address( array $address ): array {
		if ( self::sharing_enabled() ) {
			return array_filter( $address, static fn( $v ) => '' !== $v && null !== $v );
		}
		return array_filter(
			array(
				'first_name' => $address['first_name'] ?? '',
				'last_name'  => $address['last_name'] ?? '',
				'city'       => $address['city'] ?? '',
				'state'      => $address['state'] ?? '',
				'country'    => $address['country'] ?? '',
			),
			static fn( $v ) => '' !== $v && null !== $v
		);
	}
}
