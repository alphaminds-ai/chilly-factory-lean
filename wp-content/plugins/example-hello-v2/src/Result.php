<?php
declare(strict_types=1);
namespace ChillyLean;
/** Result-style return: domain failure is a value, never silent coercion. */
final class Result {
	private function __construct( private mixed $value, private ?string $error ) {}
	public static function ok( mixed $value ): self { return new self( $value, null ); }
	public static function err( string $error ): self { return new self( null, $error ); }
	public function isOk(): bool { return null === $this->error; }
	public function value(): mixed { return $this->value; }
	public function error(): ?string { return $this->error; }
}
