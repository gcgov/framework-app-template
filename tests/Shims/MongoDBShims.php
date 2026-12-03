<?php

declare(strict_types=1);

namespace MongoDB\BSON {

	interface Type {}

	interface Serializable extends Type {
		public function bsonSerialize(): array|object;
	}

	interface Unserializable {
		public function bsonUnserialize( array $data ): void;
	}

	interface Persistable extends Serializable, Unserializable {}

	interface ObjectIdInterface extends \Stringable {
		public function __toString(): string;
		public function getTimestamp(): int;
	}

	if ( !class_exists( ObjectId::class, false ) ) {
		final class ObjectId implements Type, ObjectIdInterface, \JsonSerializable {
			private string $hex;

			public function __construct( ?string $id = null ) {
				if ( $id === null ) {
					$this->hex = bin2hex( random_bytes( 12 ) );
				}
				else {
					if ( !preg_match( '/^[0-9a-f]{24}$/i', $id ) ) {
						throw new \InvalidArgumentException( 'Invalid ObjectId hex string' );
					}
					$this->hex = strtolower( $id );
				}
			}

			public function __toString(): string {
				return $this->hex;
			}

			public function jsonSerialize(): array {
				return [ '$oid' => $this->hex ];
			}

			public function getTimestamp(): int {
				return (int) hexdec( substr( $this->hex, 0, 8 ) );
			}
		}
	}

	if ( !class_exists( UTCDateTime::class, false ) ) {
		final class UTCDateTime implements Type, \Stringable {
			private int $milliseconds;

			public function __construct( int|string|\DateTimeInterface|null $milliseconds = null ) {
				if ( $milliseconds === null ) {
					$this->milliseconds = (int) floor( microtime( true ) * 1000 );
				}
				elseif ( $milliseconds instanceof \DateTimeInterface ) {
					$this->milliseconds = (int) $milliseconds->format( 'Uv' );
				}
				else {
					$this->milliseconds = (int) $milliseconds;
				}
			}

			public function toDateTime(): \DateTime {
				return \DateTime::createFromFormat( 'U.v', sprintf( '%d.%03d', intdiv( $this->milliseconds, 1000 ), abs( $this->milliseconds ) % 1000 ), new \DateTimeZone( 'UTC' ) ) ?: new \DateTime( '@' . intdiv( $this->milliseconds, 1000 ) );
			}

			public function __toString(): string {
				return (string) $this->milliseconds;
			}
		}
	}
}

namespace MongoDB\Driver\Exception {

	if ( !interface_exists( Exception::class, false ) ) {
		interface Exception extends \Throwable {}
	}

	if ( !class_exists( RuntimeException::class, false ) ) {
		class RuntimeException extends \RuntimeException implements Exception {}
	}

	if ( !class_exists( InvalidArgumentException::class, false ) ) {
		class InvalidArgumentException extends \InvalidArgumentException implements Exception {}
	}

	if ( !class_exists( CommandException::class, false ) ) {
		class CommandException extends RuntimeException {}
	}
}
