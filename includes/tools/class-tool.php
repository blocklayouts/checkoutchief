<?php
/**
 * Base class for every tool the AI can call.
 *
 * @package CheckoutChief
 */

namespace CheckoutChief\Tools;

defined( 'ABSPATH' ) || exit;

abstract class Tool {

	/** Machine name, e.g. search_products. */
	abstract public function name(): string;

	abstract public function title(): string;

	abstract public function description(): string;

	/** JSON Schema "properties" for the arguments. */
	abstract protected function properties(): array;

	/**
	 * @param array $args Validated arguments.
	 * @param array $ctx  {user_id, client_id}.
	 * @return array|\WP_Error
	 */
	abstract protected function execute( array $args, array $ctx );

	protected function required(): array {
		return array();
	}

	public function is_write(): bool {
		return false;
	}

	public function is_destructive(): bool {
		return false;
	}

	/** WordPress capability the connected user needs. */
	public function capability(): string {
		return 'manage_woocommerce';
	}

	public function input_schema(): array {
		$schema = array(
			'type'                 => 'object',
			'properties'           => $this->properties() ?: new \stdClass(),
			'additionalProperties' => false,
		);
		if ( $this->required() ) {
			$schema['required'] = $this->required();
		}
		return $schema;
	}

	/** MCP tool definition for tools/list. */
	public function definition(): array {
		return array(
			'name'        => $this->name(),
			'title'       => $this->title(),
			'description' => $this->description(),
			'inputSchema' => $this->input_schema(),
			'annotations' => array(
				'title'           => $this->title(),
				'readOnlyHint'    => ! $this->is_write(),
				'destructiveHint' => $this->is_destructive(),
				'idempotentHint'  => ! $this->is_write(),
				'openWorldHint'   => false,
			),
		);
	}

	/**
	 * Validates arguments against the schema, then executes.
	 *
	 * @return array|\WP_Error
	 */
	public function run( array $args, array $ctx ) {
		$args = $this->validate( $args );
		if ( is_wp_error( $args ) ) {
			return $args;
		}
		return $this->execute( $args, $ctx );
	}

	/**
	 * Light JSON Schema validation and coercion (types, enums, min/max, required, defaults).
	 *
	 * @return array|\WP_Error
	 */
	protected function validate( array $args ) {
		$props = $this->properties();
		$out   = array();

		foreach ( $args as $key => $value ) {
			if ( ! isset( $props[ $key ] ) ) {
				return $this->invalid( sprintf( 'Unknown argument "%s".', $key ) );
			}
		}
		foreach ( $this->required() as $key ) {
			if ( ! array_key_exists( $key, $args ) || null === $args[ $key ] || '' === $args[ $key ] ) {
				return $this->invalid( sprintf( 'Missing required argument "%s".', $key ) );
			}
		}

		foreach ( $props as $key => $schema ) {
			if ( ! array_key_exists( $key, $args ) || null === $args[ $key ] ) {
				if ( array_key_exists( 'default', $schema ) ) {
					$out[ $key ] = $schema['default'];
				}
				continue;
			}
			$value     = $args[ $key ];
			$type      = (array) ( $schema['type'] ?? 'string' );
			$text_like = is_string( $value ) || is_int( $value ) || is_float( $value ); // Numbers are accepted for text fields.

			if ( in_array( 'integer', $type, true ) && is_numeric( $value ) && (int) $value == $value ) { // phpcs:ignore Universal.Operators.StrictComparisons
				$value = (int) $value;
			} elseif ( in_array( 'number', $type, true ) && is_numeric( $value ) ) {
				$value = $value + 0;
			} elseif ( in_array( 'boolean', $type, true ) && ( is_bool( $value ) || in_array( $value, array( 'true', 'false', 0, 1, '0', '1' ), true ) ) ) {
				$value = filter_var( $value, FILTER_VALIDATE_BOOLEAN );
			} elseif ( in_array( 'string', $type, true ) && $text_like ) {
				$value = sanitize_text_field( (string) $value );
			} elseif ( in_array( 'array', $type, true ) && is_array( $value ) ) {
				$value = array_map( static fn( $v ) => is_scalar( $v ) ? sanitize_text_field( (string) $v ) : '', array_values( $value ) );
			} else {
				return $this->invalid( sprintf( 'Argument "%s" must be of type %s.', $key, implode( ' or ', $type ) ) );
			}

			if ( isset( $schema['enum'] ) ) {
				$values = is_array( $value ) ? $value : array( $value );
				foreach ( $values as $v ) {
					if ( ! in_array( $v, $schema['enum'], true ) ) {
						return $this->invalid( sprintf( 'Argument "%s" must be one of: %s.', $key, implode( ', ', $schema['enum'] ) ) );
					}
				}
			}
			if ( isset( $schema['items']['enum'] ) && is_array( $value ) ) {
				foreach ( $value as $v ) {
					if ( ! in_array( $v, $schema['items']['enum'], true ) ) {
						return $this->invalid( sprintf( 'Argument "%s" values must be among: %s.', $key, implode( ', ', $schema['items']['enum'] ) ) );
					}
				}
			}
			if ( is_int( $value ) || is_float( $value ) ) {
				if ( isset( $schema['minimum'] ) && $value < $schema['minimum'] ) {
					return $this->invalid( sprintf( 'Argument "%s" must be at least %s.', $key, $schema['minimum'] ) );
				}
				if ( isset( $schema['maximum'] ) && $value > $schema['maximum'] ) {
					return $this->invalid( sprintf( 'Argument "%s" must be at most %s.', $key, $schema['maximum'] ) );
				}
			}
			if ( isset( $schema['pattern'] ) && is_string( $value ) && '' !== $value && ! preg_match( '/' . $schema['pattern'] . '/', $value ) ) {
				return $this->invalid( sprintf( 'Argument "%s" has the wrong format.', $key ) );
			}
			$out[ $key ] = $value;
		}
		return $out;
	}

	protected function invalid( string $message ): \WP_Error {
		return new \WP_Error( 'checkoutchief_invalid_argument', $message );
	}

	/* Shared schema snippets. */

	protected static function limit_prop( int $default = 20, int $max = 50 ): array {
		return array(
			'type'        => 'integer',
			'minimum'     => 1,
			'maximum'     => $max,
			'default'     => $default,
			'description' => sprintf( 'Results per page (1 to %d).', $max ),
		);
	}

	protected static function page_prop(): array {
		return array(
			'type'        => 'integer',
			'minimum'     => 1,
			'default'     => 1,
			'description' => 'Page number, starting at 1.',
		);
	}

	protected static function date_prop( string $description ): array {
		return array(
			'type'        => 'string',
			'pattern'     => '^\d{4}-\d{2}-\d{2}$',
			'description' => $description . ' Format YYYY-MM-DD, store time zone.',
		);
	}
}
