<?php

use PHPUnit\Framework\TestCase;

/**
 * Compares a connection that reuses syntax trees with one that parses every
 * statement. Both must behave the same.
 */
class WP_MySQL_On_SQLite_AST_Cache_Tests extends TestCase {
	/** @var WP_MySQL_On_SQLite */
	private $cached;

	/** @var WP_MySQL_On_SQLite */
	private $uncached;

	public function setUp(): void {
		$this->cached   = new WP_MySQL_On_SQLite( 'mysql-on-sqlite:path=:memory:;dbname=wp' );
		$this->uncached = new WP_MySQL_On_SQLite( 'mysql-on-sqlite:path=:memory:;dbname=wp' );
	}

	public function tearDown(): void {
		// PHPUnit keeps the test object, and with it the cached trees.
		unset( $this->cached, $this->uncached );
	}

	public function testStatementsWithTheSameTokenIdsShareOneTree(): void {
		$this->assertSameBehavior( "SELECT 'a'" );
		$trees = $this->get_cached_trees();

		$result = $this->assertSameBehavior( "select /* comment */\n 'a longer value' -- end" );
		$this->assertSame( array( array( 'a longer value' ) ), $result['rows'] );
		$this->assertSame( $trees, $this->get_cached_trees() );

		$this->assertSameBehavior( 'SELECT 1' );
		$this->assertCount( 2, $this->get_cached_trees() );
	}

	public function testOtherValues(): void {
		$this->create_tables();
		foreach ( array( 1, 2, 3, 40, 500 ) as $i ) {
			$this->assertSameBehavior( "INSERT INTO t (name, score) VALUES ('name $i', $i)" );
			$this->assertSameBehavior( "INSERT INTO t (id, name, score) VALUES ($i, 'dup', 0) ON DUPLICATE KEY UPDATE score = score + $i" );
			$this->assertSameBehavior( "REPLACE INTO t (id, name) VALUES ($i, 'replaced $i')" );
			$this->assertSameBehavior( "SELECT SQL_CALC_FOUND_ROWS id, name AS `alias $i`, score + $i FROM t WHERE id <= $i ORDER BY id LIMIT 2" );
			$this->assertSameBehavior( 'SELECT FOUND_ROWS()' );
			$this->assertSameBehavior( "SELECT a.id, b.name FROM t a JOIN t b ON a.id = b.id AND b.id IN (SELECT id FROM t WHERE id > $i)" );
			$this->assertSameBehavior( "UPDATE t JOIN u ON t.id = u.t_id SET t.score = $i WHERE u.t_id = $i" );
			$this->assertSameBehavior( "SELECT status, COUNT(*) FROM t GROUP BY status HAVING COUNT(*) > $i" );
			$this->assertSameBehavior( "SELECT DATE_ADD('2024-01-31', INTERVAL $i DAY), CONCAT('a', $i), $i LIKE '4%'" );
			$this->assertSameBehavior( "SET @v = $i" );
			$this->assertSameBehavior( 'SELECT @v' );
			$this->assertSameBehavior( "DELETE FROM t WHERE id = $i" );
		}
	}

	public function testOtherIdentifiers(): void {
		foreach ( array( 'a', 'longer_name', '`c d`', '`e``f`' ) as $name ) {
			$this->assertSameBehavior( "CREATE TABLE $name (id INT PRIMARY KEY AUTO_INCREMENT, $name INT DEFAULT 5)" );
			$this->assertSameBehavior( "INSERT INTO $name ($name) VALUES (7)" );
			$this->assertSameBehavior( "SELECT x.$name FROM $name x" );
			$this->assertSameBehavior( "SHOW CREATE TABLE $name" );
			$this->assertSameBehavior( "DROP TABLE $name" );
			$this->assertSameBehavior( "SELECT * FROM $name" );
		}
	}

	public function testOtherQuotesAndEscapes(): void {
		$this->create_tables();
		$literals = array( "'it''s'", "'it\\'s \\\\ \\n \\0 \\% \\_ \\x'", "''", "'árbol 🙂'", "'; DROP TABLE t; --'", "'\xff\xfe'", '"it\'s"', '"dou""ble"' );
		foreach ( $literals as $literal ) {
			$this->assertSameBehavior( "SELECT $literal, HEX($literal), LENGTH($literal)" );
			$this->assertSameBehavior( "INSERT INTO t (name) VALUES ($literal)" );
			$this->assertSameBehavior( "SELECT id, name FROM t WHERE name = $literal OR name LIKE $literal" );
		}
	}

	public function testSqlModeChanges(): void {
		$this->create_tables();
		$this->assertSameBehavior( "INSERT INTO t (name) VALUES ('a')" );
		foreach ( array( '', 'ANSI_QUOTES', 'PIPES_AS_CONCAT', 'STRICT_ALL_TABLES', 'IGNORE_SPACE', 'HIGH_NOT_PRECEDENCE', '' ) as $i => $mode ) {
			$this->assertSameBehavior( "SET SESSION sql_mode = '$mode'" );
			$this->assertSameBehavior( 'SELECT "name", \'x\' || \'y\', NOT 1 BETWEEN -5 AND 5 FROM t' );
			$this->assertSameBehavior( 'SELECT COUNT (*) FROM t' );
			$this->assertSameBehavior( "INSERT INTO t (score) VALUES ('$i abc')" );
		}
	}

	/**
	 * The driver doesn't support NO_BACKSLASH_ESCAPES, but the lexer does.
	 */
	public function testCopiedTokensKeepTheEscapingMode(): void {
		$sql    = "'a\\n'";
		$token  = ( new WP_MySQL_Lexer( $sql ) )->remaining_tokens()[0];
		$source = ( new WP_MySQL_Lexer( " $sql", 80038, array( 'NO_BACKSLASH_ESCAPES' ) ) )->remaining_tokens()[0];
		$this->assertSame( "a\n", $token->get_value() );
		$token->copy_source( $source );
		$this->assertSame( 'a\\n', $token->get_value() );
		$this->assertEquals( $source, $token );
	}

	public function testSchemaChangesBetweenTwoRuns(): void {
		$this->create_tables();
		$changes = array(
			'SELECT 1',
			'ALTER TABLE t MODIFY COLUMN score VARCHAR(20) NOT NULL',
			"ALTER TABLE t ADD COLUMN extra DATETIME NOT NULL DEFAULT '2024-01-01 00:00:00'",
			'ALTER TABLE t DROP COLUMN name',
			'DROP TABLE t',
			'CREATE TABLE t (id INT, score INT)',
			'USE information_schema',
			'USE wp',
		);
		foreach ( $changes as $change ) {
			$this->assertSameBehavior( $change );
			$this->assertSameBehavior( "INSERT INTO t (name) VALUES ('x')" );
			$this->assertSameBehavior( 'INSERT INTO t VALUES (NULL, 1, 2, 3)' );
			$this->assertSameBehavior( "UPDATE t SET score = '7' WHERE id = 1" );
			$this->assertSameBehavior( 'SELECT * FROM t' );
		}
	}

	/**
	 * CREATE TABLE and ALTER TABLE parse the stored expressions of the table while
	 * the tree of the statement is in use.
	 */
	public function testNestedParsing(): void {
		foreach ( array( 1, 2, 3 ) as $i ) {
			$this->assertSameBehavior( "SELECT ($i + $i)" );
			$this->assertSameBehavior( "CREATE TABLE n$i (id INT, a INT DEFAULT ($i + $i), CHECK (id > $i), CHECK (id < 9$i))" );
			$this->assertSameBehavior( "ALTER TABLE n$i ADD COLUMN c$i INT DEFAULT ($i + 6)" );
			$this->assertSameBehavior( "INSERT INTO n$i (id) VALUES (5)" );
			$this->assertSameBehavior( "INSERT INTO n$i (id) VALUES ($i)" );
			$this->assertSameBehavior( "SELECT * FROM n$i" );
			$this->assertSameBehavior( "SHOW CREATE TABLE n$i" );
		}
	}

	/**
	 * A callback can run in the middle of a statement and query the same
	 * connection with the same token IDs.
	 */
	public function testNestedQueryWithTheSameTokenIds(): void {
		$this->assertSameBehavior( "SET @a = 'warm', @b = 'up'" );
		foreach ( array( $this->cached, $this->uncached ) as $driver ) {
			$nested = false;
			$driver->get_connection()->set_query_logger(
				function () use ( $driver, &$nested ) {
					if ( ! $nested ) {
						$nested = true;
						$driver->query( "SET @c = 'nested', @d = 'nested'" );
					}
				}
			);
			$driver->query( "SET @a = 'outer a', @b = 'outer b'" );
			$driver->get_connection()->set_query_logger( null );
		}
		$result = $this->assertSameBehavior( 'SELECT @a, @b, @c, @d' );
		$this->assertSame( array( array( 'outer a', 'outer b', 'nested', 'nested' ) ), $result['rows'] );
	}

	public function testErrors(): void {
		$this->create_tables();
		foreach ( array( 1, 2, 3 ) as $i ) {
			// The first run succeeds, and the next ones fail with a duplicate key.
			$this->assertSameBehavior( "INSERT INTO t (id, name) VALUES (9, 'row $i')" );
			$this->assertSameBehavior( "INSERT INTO t (id, name) VALUES (1$i, 'row $i')" );
			$this->assertSameBehavior( "SELECT missing_$i FROM t" );
			$this->assertSameBehavior( "SELECT name FROM t WHERE id = $i" );

			// Statements that fail to parse, also right after a valid prefix.
			$this->assertSameBehavior( "SELECT $i" );
			$this->assertSameBehavior( "SELECT $i FROM" );
			$this->assertSameBehavior( "SELECT $i \x01" );
			$this->assertSameBehavior( "SELECT 'unterminated $i" );
			$this->assertSameBehavior( "SELECT $i; SELECT $i" );
			$this->assertSameBehavior( "SELECT $i;" );
			$this->assertSameBehavior( '' );
		}
	}

	public function testFailedStatementsAreNotCached(): void {
		$this->create_tables();
		$this->assertSameBehavior( "INSERT INTO t (id, name) VALUES (1, 'a')" );
		$count = count( $this->get_cached_trees() );
		$this->assertSameBehavior( "INSERT INTO t (id, name) VALUES (1, 'a')" );
		$this->assertCount( $count - 1, $this->get_cached_trees() );
		$this->assertSameBehavior( 'SELECT 1; SELECT 1' );
		$this->assertCount( $count - 1, $this->get_cached_trees() );
	}

	public function testOpenResultsAndMetadataSurviveTheNextStatement(): void {
		$this->create_tables();
		$this->assertSameBehavior( "INSERT INTO t (name, score) VALUES ('a', 1), ('b', 2), ('c', 3)" );
		$results = array();
		foreach ( array( $this->cached, $this->uncached ) as $driver ) {
			$first     = $driver->query( 'SELECT name AS first_alias FROM t WHERE id > 0 ORDER BY id' );
			$row       = $first->fetch( PDO::FETCH_ASSOC );
			$second    = $driver->query( 'SELECT score AS second_alias FROM t WHERE id > 1 ORDER BY id' );
			$results[] = array(
				$row,
				$second->getColumnMeta( 0 ),
				$first->getColumnMeta( 0 ),
				$first->fetchAll( PDO::FETCH_ASSOC ),
				$second->fetchAll( PDO::FETCH_ASSOC ),
			);
		}
		$this->assertSame( $results[1], $results[0] );
		$this->assertSame( 'first_alias', $results[0][2]['name'] );
	}

	public function testTreesFromCreateParserAreIndependent(): void {
		$this->cached->query( 'SELECT 1' );
		$ast = $this->cached->create_parser( 'SELECT 2' )->parse();
		$this->cached->query( 'SELECT 3' );
		$this->assertSame( '2', $ast->get_first_descendant_token( WP_MySQL_Lexer::INT_NUMBER )->get_value() );
	}

	public function testTheSizeIsLimited(): void {
		$this->assertSameBehavior( 'SELECT 1' );
		$this->assertSameBehavior( "SELECT 'a'" );
		list( $used, $unused ) = $this->get_cached_trees();

		// "assertSameBehavior()" checks the limit after each statement.
		for ( $i = 2; $i <= 100; $i++ ) {
			$this->assertSameBehavior( 'SELECT ' . implode( ', ', range( 1, $i ) ) );
			$this->assertSameBehavior( "SELECT $i" );
		}
		$trees = $this->get_cached_trees();
		$this->assertLessThan( 100, count( $trees ) );
		$this->assertContains( $used, $trees );
		$this->assertNotContains( $unused, $trees );
	}

	public function testLongStatementsAreNotCached(): void {
		$this->assertSameBehavior( "SELECT 'a'" );
		$trees = $this->get_cached_trees();
		$this->assertSameBehavior( 'SELECT ' . implode( ', ', range( 1, 1000 ) ) );
		$this->assertSame( $trees, $this->get_cached_trees() );

		// A long value counts too, also in a reused tree.
		$this->assertSameBehavior( "SELECT '" . str_repeat( 'a', 1024 * 1024 ) . "'" );
		$this->assertCount( 0, $this->get_cached_trees() );
	}

	private function create_tables(): void {
		$this->assertSameBehavior(
			"CREATE TABLE t (
				id INT NOT NULL AUTO_INCREMENT,
				name VARCHAR(255) NOT NULL DEFAULT '',
				score INT,
				status ENUM('on', 'off') DEFAULT 'on',
				PRIMARY KEY (id)
			)"
		);
		$this->assertSameBehavior( 'CREATE TABLE u (t_id INT)' );
		$this->assertSameBehavior( 'INSERT INTO u VALUES (1), (2), (3)' );
	}

	/**
	 * Run a statement on both connections and compare everything it reports.
	 *
	 * @param  string $sql The MySQL statement.
	 * @return array       The outcome of the statement.
	 */
	private function assertSameBehavior( string $sql ): array {
		$expected = $this->run_statement( $this->uncached, $sql );
		$actual   = $this->run_statement( $this->cached, $sql );
		$this->assertSame( $expected, $actual, substr( $sql, 0, 200 ) );

		// The next statement of this connection must parse again.
		$this->access_cache(
			$this->uncached,
			function () {
				$this->ast_cache      = array();
				$this->ast_cache_size = 0;
			}
		);

		// The recorded size matches the entries, and it is within the limit.
		list( $size, $entries, $max_size ) = $this->access_cache(
			$this->cached,
			function () {
				return array( $this->ast_cache_size, $this->ast_cache, self::AST_CACHE_MAX_SIZE );
			}
		);
		$this->assertSame( array_sum( array_column( $entries, 'size' ) ), $size );
		$this->assertLessThanOrEqual( $max_size, $size );
		return $actual;
	}

	private function run_statement( WP_MySQL_On_SQLite $driver, string $sql ): array {
		$outcome = array(
			'rows'  => null,
			'error' => null,
		);
		try {
			$stmt            = $driver->query( $sql );
			$outcome['meta'] = array();
			for ( $i = 0; $i < $stmt->columnCount(); $i++ ) {
				$outcome['meta'][] = $stmt->getColumnMeta( $i );
			}
			$outcome['rows']     = $stmt->columnCount() > 0 ? $stmt->fetchAll( PDO::FETCH_NUM ) : null;
			$outcome['affected'] = $stmt->rowCount();
		} catch ( PDOException $e ) {
			$outcome['error'] = array( get_class( $e ), $e->getMessage(), $e->getCode(), $e->errorInfo );
		}
		$outcome['insert_id'] = $driver->lastInsertId();
		$outcome['sqlite']    = $driver->get_last_sqlite_queries();

		// Rebuilding a table uses a temporary table with a random name.
		array_walk_recursive(
			$outcome['sqlite'],
			function ( &$value ) {
				$value = is_string( $value ) ? preg_replace( '/(_wp_sqlite_tmp_\w+_)[0-9a-f]{13}/', '$1id', $value ) : $value;
			}
		);
		return $outcome;
	}

	private function get_cached_trees(): array {
		return $this->access_cache(
			$this->cached,
			function () {
				return array_column( $this->ast_cache, 'ast' );
			}
		);
	}

	private function access_cache( WP_MySQL_On_SQLite $driver, Closure $callback ) {
		return Closure::bind( $callback, $driver, WP_MySQL_On_SQLite::class )();
	}
}
