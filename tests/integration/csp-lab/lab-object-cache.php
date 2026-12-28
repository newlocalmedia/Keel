<?php
/**
 * Lab persistent object cache (round 3, P32): core's object cache, except that
 * the `keel` group lives in wp-content/lab-cache.json across requests, with
 * expiry, the way Redis or Memcached would keep it.
 *
 * probes.cjs installs it as wp-content/object-cache.php followed by core's own
 * wp-includes/cache.php functions (with this class swapped in), and removes it
 * after P32. Lab only.
 *
 * @package keel
 */

// phpcs:ignoreFile -- Lab fixture.

require_once ABSPATH . WPINC . '/class-wp-object-cache.php';

class Keel_Lab_Object_Cache extends WP_Object_Cache {
	private function lab_file() {
		return WP_CONTENT_DIR . '/lab-cache.json';
	}

	private function lab_read() {
		$f = $this->lab_file();
		$d = is_file( $f ) ? json_decode( (string) file_get_contents( $f ), true ) : array();
		$d = is_array( $d ) ? $d : array();
		foreach ( $d as $k => $row ) {
			if ( ! empty( $row['e'] ) && $row['e'] <= time() ) {
				unset( $d[ $k ] );
			}
		}
		return $d;
	}

	private function lab_write( $d ) {
		file_put_contents( $this->lab_file(), json_encode( $d ), LOCK_EX );
	}

	public function add( $key, $data, $group = 'default', $expire = 0 ) {
		if ( 'keel' !== $group ) {
			return parent::add( $key, $data, $group, $expire );
		}
		$d = $this->lab_read();
		if ( isset( $d[ $key ] ) ) {
			return false;
		}
		$d[ $key ] = array( 'v' => $data, 'e' => $expire ? time() + (int) $expire : 0 );
		$this->lab_write( $d );
		return true;
	}

	public function set( $key, $data, $group = 'default', $expire = 0 ) {
		if ( 'keel' !== $group ) {
			return parent::set( $key, $data, $group, $expire );
		}
		$d         = $this->lab_read();
		$d[ $key ] = array( 'v' => $data, 'e' => $expire ? time() + (int) $expire : 0 );
		$this->lab_write( $d );
		return true;
	}

	public function get( $key, $group = 'default', $force = false, &$found = null ) {
		if ( 'keel' !== $group ) {
			return parent::get( $key, $group, $force, $found );
		}
		$d     = $this->lab_read();
		$found = isset( $d[ $key ] );
		return $found ? $d[ $key ]['v'] : false;
	}

	public function delete( $key, $group = 'default', $deprecated = false ) {
		if ( 'keel' !== $group ) {
			return parent::delete( $key, $group, $deprecated );
		}
		$d = $this->lab_read();
		if ( ! isset( $d[ $key ] ) ) {
			return false;
		}
		unset( $d[ $key ] );
		$this->lab_write( $d );
		return true;
	}
}
