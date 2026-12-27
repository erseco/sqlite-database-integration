<?php

use PHPUnit\Framework\TestCase;

class WP_MySQL_Parser_Repetition_Tests extends TestCase {
	public function test_large_insert_preserves_row_order_and_separators(): void {
		$rows = '(' . implode( '),(', range( 1, 2000 ) ) . ')';
		$ast  = $this->parse( "INSERT INTO t VALUES $rows ON DUPLICATE KEY UPDATE id = 0" );

		$list = $ast->get_first_descendant_node( 'valueList' );
		$this->assertCount( 2000, $list->get_child_nodes( 'values' ) );
		$this->assertNotNull( $ast->get_first_descendant_node( 'insertUpdateList' ) );

		$actual = '';
		foreach ( $list->get_children() as $child ) {
			$actual .= $child instanceof WP_Parser_Node
				? $child->get_first_descendant_token()->get_bytes()
				: $child->get_bytes();
		}
		$this->assertSame( $rows, $actual );
	}

	public function test_incomplete_row_cannot_be_consumed_as_an_empty_match(): void {
		$this->assertNull( $this->parse( 'INSERT INTO t VALUES (1),(2),' ) );
		$this->assertNull( $this->parse( 'INSERT INTO t VALUES (1),(2),(3' ) );
		$this->assertNull( $this->parse( "INSERT INTO t VALUES (1),(2),('unfinished" ) );
	}

	public function test_alter_database_requires_one_or_more_options(): void {
		$this->assertNull( $this->parse( 'ALTER DATABASE db1' ) );

		$ast = $this->parse( 'ALTER DATABASE db1 CHARACTER SET utf8 COLLATE utf8_general_ci' );
		$this->assertCount( 2, $ast->get_first_descendant_node( 'alterDatabase' )->get_child_nodes( 'createDatabaseOption' ) );
	}

	public function test_repeated_rows_have_the_trees_of_single_rows(): void {
		// Neighbors with the same token IDs, and neighbors with other ones.
		$rows = array(
			"(1, 'a', NULL)",
			"(2, 'b', NULL)",
			"(3, 'c', 4)",
			"(5, 'd', 6)",
			"(-7, 'e', 8)",
			"(-9, 'f', 10)",
			"(1 + 2, CONCAT('g', 'h'), (3))",
			"(4 + 5, CONCAT('i', 'j'), (6))",
			"(4 + 5 * 6, CONCAT('k'), DEFAULT)",
			'((SELECT id FROM t LIMIT 1), _binary 0x41, 1 IN (1, 2, 3))',
			'((SELECT id FROM t LIMIT 2), _binary 0x42, 1 IN (4, 5, 6))',
			'((SELECT id FROM t), _binary 0x42, 1 IN (4, 5, 6, 7))',
			"(1, 'l', 2)",
		);

		$expected = array();
		foreach ( $rows as $row ) {
			$expected[] = $this->dump( $this->parse( "INSERT INTO t VALUES $row" )->get_first_descendant_node( 'values' ) );
		}

		$list = $this->parse( 'INSERT INTO t VALUES ' . implode( ', ', $rows ) )->get_first_descendant_node( 'valueList' );
		$this->assertSame( $expected, array_map( array( $this, 'dump' ), $list->get_child_nodes( 'values' ) ) );
	}

	public function test_repeated_expressions_end_where_single_ones_do(): void {
		// The token after an item can make the item longer.
		$items = array( '1', '2', '3 + 4', '5', '6 * 7', '8 * 9', "'a'", "'b' 'c'", "'d'", 'x', 'y', 'f(1)', 'z.a', 'z.b' );

		$expected = array();
		foreach ( $items as $item ) {
			$expected[] = $this->dump( $this->parse( "SELECT 1 IN ($item)" )->get_first_descendant_node( 'exprList' )->get_first_child_node() );
		}

		$list = $this->parse( 'SELECT 1 IN (' . implode( ', ', $items ) . ')' )->get_first_descendant_node( 'exprList' );
		$this->assertSame( $expected, array_map( array( $this, 'dump' ), $list->get_child_nodes() ) );
	}

	private function dump( WP_Parser_Node $node ): string {
		$dump = '';
		foreach ( $node->get_children() as $child ) {
			$dump .= $child instanceof WP_Parser_Node
				? "[{$child->rule_name}\n{$this->dump( $child )}]\n"
				: $child->get_bytes() . "\n";
		}
		return $dump;
	}

	private function parse( string $sql ): ?WP_Parser_Node {
		$grammar = new WP_Parser_Grammar( include __DIR__ . '/../../src/mysql/mysql-grammar.php' );
		$lexer   = new WP_MySQL_Lexer( $sql );
		$parser  = new WP_MySQL_Parser( $grammar, $lexer->remaining_tokens() );
		return $parser->parse();
	}
}
