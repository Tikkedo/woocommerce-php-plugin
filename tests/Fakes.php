<?php
// Dobles de WC_Order, WC_Order_Refund y sus líneas, con solo los métodos que usa Tikkedo_Payload.

final class FakeLine {
	public function __construct( private string $name, private float $quantity, private float $total, private float $tax ) {}
	public function get_name() { return $this->name; }
	public function get_quantity() { return $this->quantity; }
	public function get_total() { return $this->total; }
	public function get_total_tax() { return $this->tax; }
}

final class FakeOrder {
	/** @param FakeLine[] $lines */
	public function __construct( private array $lines, private array $meta = array(), private string $currency = 'PEN', private array $billing = array() ) {}
	public ?float $total = null;
	public function get_items( $types = 'line_item' ) { return $this->lines; }
	public function get_total() { return $this->total ?? round( array_sum( array_map( static fn( $l ) => $l->get_total() + $l->get_total_tax(), $this->lines ) ), 2 ); }
	public function get_meta( $key ) { return $this->meta[ $key ] ?? ''; }
	public function get_currency() { return $this->currency; }
	public function get_billing_first_name() { return $this->billing['first_name'] ?? ''; }
	public function get_billing_last_name() { return $this->billing['last_name'] ?? ''; }
	public function get_billing_address_1() { return $this->billing['address_1'] ?? ''; }
	public function get_billing_city() { return $this->billing['city'] ?? ''; }
	public function get_billing_email() { return $this->billing['email'] ?? ''; }
}

final class FakeErrors {
	public array $errors = array();
	public function add( $code, $message ) { $this->errors[ $code ] = $message; }
}
