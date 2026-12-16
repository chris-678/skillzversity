<?php
/**
 * Skillzversity Memcached object cache drop-in.
 * Single-site, Memcached extension, 127.0.0.1:11211.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

class SV_Object_Cache {
	private $mc;
	private $cache = array();
	private $non_persistent = array( 'comment', 'counts', 'plugins' );
	private $global_groups = array( 'blog-details', 'blog-id-cache', 'blog-lookup', 'global-posts', 'networks', 'sites', 'site-details', 'site-lookup', 'site-options', 'site-transient', 'users', 'useremail', 'userlogins', 'usermeta', 'user_meta', 'userslugs' );
	public $cache_hits = 0;
	public $cache_misses = 0;
	private $prefix;

	public function __construct() {
		$this->prefix = 'sv_' . substr( md5( ABSPATH ), 0, 8 ) . '_';
		if ( class_exists( 'Memcached' ) ) {
			$this->mc = new Memcached();
			$this->mc->addServer( '127.0.0.1', 11211 );
			$this->mc->setOption( Memcached::OPT_TCP_NODELAY, true );
		}
	}
	private function key( $key, $group ) { return $this->prefix . $group . ':' . $key; }
	private function persistent( $group ) { return ! in_array( $group, $this->non_persistent, true ); }

	public function get( $key, $group = 'default', $force = false, &$found = null ) {
		$found = false;
		if ( ! $force && isset( $this->cache[ $group ][ $key ] ) ) {
			$found = true; $this->cache_hits++;
			return is_object( $this->cache[ $group ][ $key ] ) ? clone $this->cache[ $group ][ $key ] : $this->cache[ $group ][ $key ];
		}
		if ( $this->mc && $this->persistent( $group ) ) {
			$v = $this->mc->get( $this->key( $key, $group ) );
			if ( $this->mc->getResultCode() === Memcached::RES_SUCCESS ) {
				$found = true; $this->cache_hits++;
				$this->cache[ $group ][ $key ] = $v;
				return is_object( $v ) ? clone $v : $v;
			}
		}
		$this->cache_misses++;
		return false;
	}
	public function set( $key, $data, $group = 'default', $expire = 0 ) {
		$this->cache[ $group ][ $key ] = $data;
		if ( $this->mc && $this->persistent( $group ) ) {
			return $this->mc->set( $this->key( $key, $group ), $data, (int) $expire );
		}
		return true;
	}
	public function add( $key, $data, $group = 'default', $expire = 0 ) {
		if ( isset( $this->cache[ $group ][ $key ] ) ) { return false; }
		if ( $this->mc && $this->persistent( $group ) ) {
			$ok = $this->mc->add( $this->key( $key, $group ), $data, (int) $expire );
			if ( $ok ) { $this->cache[ $group ][ $key ] = $data; }
			return $ok;
		}
		$this->cache[ $group ][ $key ] = $data;
		return true;
	}
	public function replace( $key, $data, $group = 'default', $expire = 0 ) {
		$found = null; $this->get( $key, $group, false, $found );
		if ( ! $found ) { return false; }
		return $this->set( $key, $data, $group, $expire );
	}
	public function delete( $key, $group = 'default' ) {
		unset( $this->cache[ $group ][ $key ] );
		if ( $this->mc && $this->persistent( $group ) ) { return $this->mc->delete( $this->key( $key, $group ) ); }
		return true;
	}
	public function incr( $key, $offset = 1, $group = 'default' ) {
		$v = $this->get( $key, $group );
		if ( false === $v ) { return false; }
		$v = (int) $v + (int) $offset; $this->set( $key, $v, $group ); return $v;
	}
	public function decr( $key, $offset = 1, $group = 'default' ) { return $this->incr( $key, - (int) $offset, $group ); }
	public function flush() {
		$this->cache = array();
		if ( $this->mc ) { return $this->mc->flush(); }
		return true;
	}
	public function add_global_groups( $groups ) { $this->global_groups = array_merge( $this->global_groups, (array) $groups ); }
	public function add_non_persistent_groups( $groups ) { $this->non_persistent = array_merge( $this->non_persistent, (array) $groups ); }
	public function switch_to_blog( $blog_id ) {}
	public function get_multiple( $keys, $group = 'default' ) {
		$out = array(); $need = array();
		foreach ( (array) $keys as $k ) {
			if ( isset( $this->cache[ $group ][ $k ] ) ) { $out[ $k ] = $this->cache[ $group ][ $k ]; $this->cache_hits++; }
			else { $need[] = $k; }
		}
		if ( $need && $this->mc && $this->persistent( $group ) ) {
			$mk = array(); foreach ( $need as $k ) { $mk[ $this->key( $k, $group ) ] = $k; }
			$res = $this->mc->getMulti( array_keys( $mk ) );
			if ( is_array( $res ) ) {
				foreach ( $res as $mk_key => $v ) { $k = $mk[ $mk_key ]; $out[ $k ] = $v; $this->cache[ $group ][ $k ] = $v; $this->cache_hits++; }
			}
		}
		foreach ( $need as $k ) { if ( ! array_key_exists( $k, $out ) ) { $out[ $k ] = false; $this->cache_misses++; } }
		return $out;
	}
	public function set_multiple( $data, $group = 'default', $expire = 0 ) {
		foreach ( (array) $data as $k => $v ) { $this->set( $k, $v, $group, $expire ); }
		return true;
	}
	public function delete_multiple( $keys, $group = 'default' ) {
		foreach ( (array) $keys as $k ) { $this->delete( $k, $group ); }
		return true;
	}
	public function supports( $feature ) { return in_array( $feature, array( 'add_multiple', 'set_multiple', 'get_multiple', 'delete_multiple' ), true ); }
	public function stats() { echo 'SV Memcached cache: hits ' . (int) $this->cache_hits . ', misses ' . (int) $this->cache_misses; }
}

function wp_cache_init() { $GLOBALS['wp_object_cache'] = new SV_Object_Cache(); }
function wp_cache_get( $key, $group = '', $force = false, &$found = null ) { return $GLOBALS['wp_object_cache']->get( $key, $group ?: 'default', $force, $found ); }
function wp_cache_set( $key, $data, $group = '', $expire = 0 ) { return $GLOBALS['wp_object_cache']->set( $key, $data, $group ?: 'default', $expire ); }
function wp_cache_add( $key, $data, $group = '', $expire = 0 ) { return $GLOBALS['wp_object_cache']->add( $key, $data, $group ?: 'default', $expire ); }
function wp_cache_replace( $key, $data, $group = '', $expire = 0 ) { return $GLOBALS['wp_object_cache']->replace( $key, $data, $group ?: 'default', $expire ); }
function wp_cache_delete( $key, $group = '' ) { return $GLOBALS['wp_object_cache']->delete( $key, $group ?: 'default' ); }
function wp_cache_incr( $key, $offset = 1, $group = '' ) { return $GLOBALS['wp_object_cache']->incr( $key, $offset, $group ?: 'default' ); }
function wp_cache_decr( $key, $offset = 1, $group = '' ) { return $GLOBALS['wp_object_cache']->decr( $key, $offset, $group ?: 'default' ); }
function wp_cache_flush() { return $GLOBALS['wp_object_cache']->flush(); }
function wp_cache_add_global_groups( $groups ) { $GLOBALS['wp_object_cache']->add_global_groups( $groups ); }
function wp_cache_add_non_persistent_groups( $groups ) { $GLOBALS['wp_object_cache']->add_non_persistent_groups( $groups ); }
function wp_cache_switch_to_blog( $blog_id ) {}
function wp_cache_close() { return true; }
function wp_cache_get_multiple( $keys, $group = '' ) { return $GLOBALS['wp_object_cache']->get_multiple( $keys, $group ?: 'default' ); }
function wp_cache_set_multiple( $data, $group = '', $expire = 0 ) { return $GLOBALS['wp_object_cache']->set_multiple( $data, $group ?: 'default', $expire ); }
function wp_cache_delete_multiple( $keys, $group = '' ) { return $GLOBALS['wp_object_cache']->delete_multiple( $keys, $group ?: 'default' ); }
function wp_cache_supports( $feature ) { return $GLOBALS['wp_object_cache']->supports( $feature ); }
