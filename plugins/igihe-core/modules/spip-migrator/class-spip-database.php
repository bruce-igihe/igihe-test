<?php
/**
 * SPIP Database Connection Handler
 *
 * @package Igihe_Core_V3
 * @subpackage Modules
 */

namespace Igihe_Core_V3\Modules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SPIP_Database
 * Handles SPIP database connections and operations
 */
class SPIP_Database {

	/**
	 * Get SPIP database connection
	 *
	 * @return \mysqli|array Returns mysqli connection or error array
	 */
	public static function get_connection() {
		$settings = SPIP_Migrator_Settings::get_settings();
		$host     = $settings['spip_db_host'];
		$database = $settings['spip_db_name'];
		$user     = $settings['spip_db_user'];
		$password = $settings['spip_db_password'];

		if ( empty( $host ) || empty( $database ) || empty( $user ) ) {
			return array(
				'success' => false,
				'message' => 'SPIP database settings are not configured.',
			);
		}

		try {
			$connection = @mysqli_connect( $host, $user, $password, $database );

			if ( ! $connection ) {
				return array(
					'success' => false,
					'message' => sprintf( 'Connection failed: %s', mysqli_connect_error() ),
				);
			}

			// Set UTF-8 encoding
			mysqli_set_charset( $connection, 'utf8mb4' );

			// Allow zero dates in SPIP source (legacy data)
			$mode_sql = "SET SESSION sql_mode = REPLACE(REPLACE(@@sql_mode,'NO_ZERO_DATE',''),'NO_ZERO_IN_DATE','')";
			if ( ! mysqli_query( $connection, $mode_sql ) ) {
				$error = mysqli_error( $connection );
				mysqli_close( $connection );
				return array(
					'success' => false,
					'message' => sprintf( 'Failed to set SQL mode: %s', $error ),
				);
			}

			return $connection;
		} catch ( \Exception $e ) {
			return array(
				'success' => false,
				'message' => $e->getMessage(),
			);
		}
	}

	/**
	 * Dynamic SELECT query builder and executor
	 *
	 * @param array $config Configuration array with:
	 *   - table: Table name (required)
	 *   - columns: Array of columns or '*' (default: '*')
	 *   - where: WHERE conditions array ['column' => 'value'] or raw string
	 *   - order_by: ORDER BY clause
	 *   - limit: LIMIT value
	 *   - offset: OFFSET value
	 * @return array Result with 'success' and 'rows' or 'message'
	 */
	public static function dynamic_select( $config ) {
		if ( empty( $config['table'] ) ) {
			return array(
				'success' => false,
				'message' => 'Table name is required.',
			);
		}

		$connection = self::get_connection();
		if ( is_array( $connection ) ) {
			return $connection; // Return error
		}

		$settings = SPIP_Migrator_Settings::get_settings();
		$prefix   = $settings['spip_db_prefix'];

		try {
			// Simple identifier validator (alphanumeric and underscore)
			$valid_ident = function( $name ) {
				return is_string( $name ) && preg_match( '/^[A-Za-z0-9_]+$/', $name );
			};

			// Build column list (allow '*', or a whitelist of identifiers)
			if ( isset( $config['columns'] ) && is_array( $config['columns'] ) ) {
				$safe_cols = array();
				foreach ( $config['columns'] as $col ) {
					if ( $valid_ident( $col ) ) {
						$safe_cols[] = "`{$col}`";
					} else {
						mysqli_close( $connection );
						return array(
							'success' => false,
							'message' => 'Invalid column identifier detected.',
						);
					}
				}
				$columns = implode( ', ', $safe_cols );
			} else {
				$columns = '*';
			}

			// Build table name safely
			if ( ! $valid_ident( $config['table'] ) ) {
				mysqli_close( $connection );
				return array(
					'success' => false,
					'message' => 'Invalid table identifier detected.',
				);
			}
			$table      = $prefix . $config['table'];
			$safe_table = "`{$table}`";
			$sql        = "SELECT {$columns} FROM {$safe_table}";

			// Build WHERE clause
			if ( ! empty( $config['where'] ) ) {
				if ( is_array( $config['where'] ) ) {
					$conditions = array();
					foreach ( $config['where'] as $column => $value ) {
						$column       = mysqli_real_escape_string( $connection, $column );
						$value        = mysqli_real_escape_string( $connection, $value );
						$conditions[] = "{$column} = '{$value}'";
					}
					$sql .= ' WHERE ' . implode( ' AND ', $conditions );
				} else {
					$sql .= ' WHERE ' . $config['where'];
				}
			}

			// Add ORDER BY (simple validation: column [ASC|DESC])
			if ( ! empty( $config['order_by'] ) ) {
				if ( preg_match( '/^[A-Za-z0-9_]+(\s+(ASC|DESC))?$/i', $config['order_by'] ) ) {
					$sql .= ' ORDER BY ' . $config['order_by'];
				}
			}

			// Add LIMIT and OFFSET
			if ( ! empty( $config['limit'] ) ) {
				$sql .= ' LIMIT ' . (int) $config['limit'];
				if ( ! empty( $config['offset'] ) ) {
					$sql .= ' OFFSET ' . (int) $config['offset'];
				}
			}

			$result = mysqli_query( $connection, $sql );

			if ( ! $result ) {
				$error = mysqli_error( $connection );
				mysqli_close( $connection );
				return array(
					'success' => false,
					'message' => sprintf( 'Query failed: %s', $error ),
					'sql'     => $sql,
				);
			}

			$rows = array();
			while ( $row = mysqli_fetch_assoc( $result ) ) {
				$rows[] = $row;
			}

			mysqli_close( $connection );

			return array(
				'success' => true,
				'rows'    => $rows,
				'count'   => count( $rows ),
			);
		} catch ( \Exception $e ) {
			if ( isset( $connection ) && $connection instanceof \mysqli ) {
				mysqli_close( $connection );
			}
			return array(
				'success' => false,
				'message' => $e->getMessage(),
			);
		}
	}

	/**
	 * Execute raw SQL query
	 * Use for cross-database operations and complex queries
	 *
	 * @param string $sql SQL query to execute
	 * @param bool   $return_rows Whether to return rows (SELECT) or affected rows (INSERT/UPDATE)
	 * @return array Result with 'success' and data or 'message'
	 */
	public static function execute_sql( $sql, $return_rows = true ) {
		$connection = self::get_connection();
		if ( is_array( $connection ) ) {
			return $connection; // Return error
		}

		try {
			$result = mysqli_query( $connection, $sql );

			if ( ! $result ) {
				$error = mysqli_error( $connection );
				mysqli_close( $connection );
				return array(
					'success' => false,
					'message' => sprintf( 'Query failed: %s', $error ),
					'sql'     => $sql,
				);
			}

			if ( $return_rows ) {
				$rows = array();
				while ( $row = mysqli_fetch_assoc( $result ) ) {
					$rows[] = $row;
				}
				mysqli_close( $connection );
				return array(
					'success' => true,
					'rows'    => $rows,
					'count'   => count( $rows ),
				);
			} else {
				$affected = mysqli_affected_rows( $connection );
				mysqli_close( $connection );
				return array(
					'success'        => true,
					'affected_rows'  => $affected,
				);
			}
		} catch ( \Exception $e ) {
			if ( isset( $connection ) && $connection instanceof \mysqli ) {
				mysqli_close( $connection );
			}
			return array(
				'success' => false,
				'message' => $e->getMessage(),
			);
		}
	}

	/**
	 * Test SPIP database connection
	 */
	public static function test_connection( $host, $database, $user, $password ) {
		try {
			$connection = @mysqli_connect( $host, $user, $password, $database );

			if ( ! $connection ) {
				return array(
					'success' => false,
					'message' => sprintf(
						'Connection failed: %s',
						mysqli_connect_error()
					),
				);
			}

			// Test connection and get database info
			$mode_sql = "SET SESSION sql_mode = REPLACE(REPLACE(@@sql_mode,'NO_ZERO_DATE',''),'NO_ZERO_IN_DATE','')";
			if ( ! mysqli_query( $connection, $mode_sql ) ) {
				$error = mysqli_error( $connection );
				mysqli_close( $connection );
				return array(
					'success' => false,
					'message' => sprintf( 'Failed to set SQL mode: %s', $error ),
				);
			}

			$query = mysqli_query( $connection, 'SELECT VERSION()' );

			if ( ! $query ) {
				mysqli_close( $connection );
				return array(
					'success' => false,
					'message' => 'Failed to execute query on SPIP database.',
				);
			}

			$result = mysqli_fetch_row( $query );
			mysqli_close( $connection );

			return array(
				'success' => true,
				'message' => sprintf(
					'Successfully connected to SPIP database. (MySQL %s)',
					$result[0]
				),
			);
		} catch ( \Exception $e ) {
			return array(
				'success' => false,
				'message' => $e->getMessage(),
			);
		}
	}

	/**
	 * Get record count from SPIP table
	 *
	 * @param array $args Array with 'table' (required) and 'condition' (optional WHERE clause).
	 * @return array Array with 'success' and either 'count' or 'message'.
	 */
	public static function get_record_count( $args = array() ) {
		// Validate arguments
		if ( empty( $args['table'] ) ) {
			return array(
				'success' => false,
				'message' => 'Table name is required.',
			);
		}

		$table     = $args['table'];
		$condition = isset( $args['condition'] ) ? $args['condition'] : null;

		$settings = SPIP_Migrator_Settings::get_settings();
		$prefix   = $settings['spip_db_prefix'];

		$connection = self::get_connection();
		if ( is_array( $connection ) ) {
			return $connection; // error array
		}

		try {
			// Validate identifier
			if ( ! preg_match( '/^[A-Za-z0-9_]+$/', $table ) ) {
				mysqli_close( $connection );
				return array(
					'success' => false,
					'message' => 'Invalid table identifier detected.',
				);
			}

			$full_table = $prefix . $table;
			$sql        = "SELECT COUNT(*) as total FROM `{$full_table}`";

			if ( ! empty( $condition ) ) {
				// Note: condition is accepted as raw string for now; ensure callers pass safe conditions
				$sql .= ' WHERE ' . $condition;
			}

			$query = mysqli_query( $connection, $sql );

			if ( ! $query ) {
				mysqli_close( $connection );
				return array(
					'success' => false,
					'message' => sprintf( 'Query failed: %s', mysqli_error( $connection ) ),
				);
			}

			$result = mysqli_fetch_assoc( $query );
			mysqli_close( $connection );

			return array(
				'success' => true,
				'count'   => (int) $result['total'],
			);
		} catch ( \Exception $e ) {
			if ( isset( $connection ) && $connection instanceof \mysqli ) {
				mysqli_close( $connection );
			}
			return array(
				'success' => false,
				'message' => $e->getMessage(),
			);
		}
	}

	/**
	 * Get table structure from SPIP database
	 *
	 * @param string $table Table name (without prefix).
	 * @return array Array with 'success' and either 'columns' or 'message'.
	 */
	public static function get_table_structure( $table ) {
		if ( empty( $table ) ) {
			return array(
				'success' => false,
				'message' => 'Table name is required.',
			);
		}

		$settings = SPIP_Migrator_Settings::get_settings();
		$host     = $settings['spip_db_host'];
		$database = $settings['spip_db_name'];
		$user     = $settings['spip_db_user'];
		$password = $settings['spip_db_password'];
		$prefix   = $settings['spip_db_prefix'];

		if ( empty( $host ) || empty( $database ) || empty( $user ) ) {
			return array(
				'success' => false,
				'message' => 'SPIP database settings are not configured.',
			);
		}

		try {
			$connection = @mysqli_connect( $host, $user, $password, $database );

			if ( ! $connection ) {
				return array(
					'success' => false,
					'message' => sprintf( 'Connection failed: %s', mysqli_connect_error() ),
				);
			}

			$full_table = $prefix . $table;
			$sql        = "DESCRIBE " . mysqli_real_escape_string( $connection, $full_table );
			$query      = mysqli_query( $connection, $sql );

			if ( ! $query ) {
				mysqli_close( $connection );
				return array(
					'success' => false,
					'message' => sprintf( 'Query failed: %s', mysqli_error( $connection ) ),
				);
			}

			$columns = array();
			while ( $row = mysqli_fetch_assoc( $query ) ) {
				$columns[] = $row;
			}

			mysqli_close( $connection );

			return array(
				'success' => true,
				'columns' => $columns,
			);
		} catch ( \Exception $e ) {
			return array(
				'success' => false,
				'message' => $e->getMessage(),
			);
		}
	}

	/**
	 * Query records from SPIP database
	 *
	 * @param array $args Array with 'table', 'columns' (optional), 'condition' (optional), 'limit' (optional).
	 * @return array Array with 'success' and either 'rows' or 'message'.
	 */
	public static function query_records( $args = array() ) {
		if ( empty( $args['table'] ) ) {
			return array(
				'success' => false,
				'message' => 'Table name is required.',
			);
		}

		$config = array(
			'table'  => $args['table'],
		);

		if ( isset( $args['columns'] ) ) {
			if ( is_array( $args['columns'] ) ) {
				$config['columns'] = $args['columns'];
			}
		}
		if ( isset( $args['condition'] ) && $args['condition'] ) {
			$config['where'] = $args['condition'];
		}
		if ( isset( $args['limit'] ) && (int) $args['limit'] > 0 ) {
			$config['limit'] = (int) $args['limit'];
		}

		return self::dynamic_select( $config );
	}

	/**
	 * Handle AJAX test connection request
	 */
	public static function handle_ajax_test_connection() {
		// Verify nonce
		if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'igihe_spip_migrator_nonce' ) ) {
			wp_send_json_error( array( 'message' => 'Security check failed.' ) );
		}

		// Check permissions
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'You do not have permission to perform this action.' ) );
		}

		// Get and validate settings
		$settings = isset( $_POST['settings'] ) ? wp_unslash( (array) $_POST['settings'] ) : array();

		$host     = isset( $settings['host'] ) ? sanitize_text_field( $settings['host'] ) : '';
		$database = isset( $settings['name'] ) ? sanitize_text_field( $settings['name'] ) : '';
		$user     = isset( $settings['user'] ) ? sanitize_text_field( $settings['user'] ) : '';
		$password = isset( $settings['password'] ) ? sanitize_text_field( $settings['password'] ) : '';

		// Validate required fields
		if ( ! $host || ! $database || ! $user ) {
			wp_send_json_error( array(
				'message' => 'Please fill in all required database fields: Host, Database Name, and Username.',
			) );
		}

		// Test connection
		$result = self::test_connection( $host, $database, $user, $password );

		if ( $result['success'] ) {
			wp_send_json_success( $result );
		} else {
			wp_send_json_error( $result );
		}
	}
}
