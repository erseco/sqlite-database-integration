<?php

use PHPUnit\Framework\TestCase;

class WP_Parser_Grammar_Tests extends TestCase {
	const TOKEN_A = 1;
	const TOKEN_B = 2;
	const TOKEN_C = 3;
	const TOKEN_D = 4;

	const RULE_QUERY    = 10;
	const RULE_ITEM     = 11;
	const RULE_NESTED   = 12;
	const RULE_OPTIONAL = 13;

	const EMPTY_BRANCH = array( WP_Parser_Grammar::EMPTY_RULE_ID );

	/**
	 * query:    optional item
	 * item:     A | B C | nested
	 * nested:   B | D
	 * optional: C | ε
	 */
	const GRAMMAR = array(
		'rules_offset' => 10,
		'rules_names'  => array( 'query', 'item', 'nested', 'optional' ),
		'grammar'      => array(
			array( array( self::RULE_OPTIONAL, self::RULE_ITEM ) ),
			array( array( self::TOKEN_A ), array( self::TOKEN_B, self::TOKEN_C ), array( self::RULE_NESTED ) ),
			array( array( self::TOKEN_B ), array( self::TOKEN_D ) ),
			array( array( self::TOKEN_C ), self::EMPTY_BRANCH ),
		),
	);

	public function test_branches_that_can_start_with_a_token(): void {
		$grammar = new WP_Parser_Grammar( self::GRAMMAR );

		// The branches keep their order. The nested rule can start with B and D.
		$b_branches = array( array( self::TOKEN_B, self::TOKEN_C ), array( self::RULE_NESTED ) );
		$this->assertSame( array( array( self::TOKEN_A ) ), $grammar->get_branches( self::RULE_ITEM, self::TOKEN_A ) );
		$this->assertSame( $b_branches, $grammar->get_branches( self::RULE_ITEM, self::TOKEN_B ) );
		$this->assertSame( array( array( self::RULE_NESTED ) ), $grammar->get_branches( self::RULE_ITEM, self::TOKEN_D ) );
		$this->assertSame( array(), $grammar->get_branches( self::RULE_ITEM, self::TOKEN_C ) );

		// The second call returns the saved branches.
		$this->assertSame( $b_branches, $grammar->get_branches( self::RULE_ITEM, self::TOKEN_B ) );
		$this->assertSame( $b_branches, $grammar->branches_by_token[ self::RULE_ITEM ][ self::TOKEN_B ] );
	}

	public function test_empty_branch_can_match_before_any_token(): void {
		$grammar = new WP_Parser_Grammar( self::GRAMMAR );

		$this->assertSame(
			array( array( self::TOKEN_C ), self::EMPTY_BRANCH ),
			$grammar->get_branches( self::RULE_OPTIONAL, self::TOKEN_C )
		);
		$this->assertSame( array( self::EMPTY_BRANCH ), $grammar->get_branches( self::RULE_OPTIONAL, self::TOKEN_A ) );

		// A rule that starts with an optional rule can start with any token.
		$this->assertSame(
			array( array( self::RULE_OPTIONAL, self::RULE_ITEM ) ),
			$grammar->get_branches( self::RULE_QUERY, self::TOKEN_A )
		);
	}

	public function test_parser_tries_the_branches_in_order(): void {
		$this->assertSame( 'query(item(1))', $this->parse( self::TOKEN_A ) );
		$this->assertSame( 'query(optional(3),item(1))', $this->parse( self::TOKEN_C, self::TOKEN_A ) );
		$this->assertSame( 'query(item(2,3))', $this->parse( self::TOKEN_B, self::TOKEN_C ) );

		// "B C" doesn't match, so the parser goes back and tries "nested".
		$this->assertSame( 'query(item(nested(2)))', $this->parse( self::TOKEN_B ) );
		$this->assertSame( 'query(item(nested(4)))', $this->parse( self::TOKEN_D ) );

		$this->assertNull( $this->parse( self::TOKEN_C ) );
		$this->assertNull( $this->parse( self::TOKEN_C, self::TOKEN_C ) );
	}

	private function parse( int ...$token_ids ): ?string {
		$tokens = array();
		foreach ( $token_ids as $i => $id ) {
			$tokens[] = new WP_Parser_Token( $id, $i, 1, 'xx' );
		}
		$ast = ( new WP_Parser( new WP_Parser_Grammar( self::GRAMMAR ), $tokens ) )->parse();
		return null === $ast ? null : $this->dump( $ast );
	}

	private function dump( WP_Parser_Node $node ): string {
		$children = array();
		foreach ( $node->get_children() as $child ) {
			$children[] = $child instanceof WP_Parser_Node ? $this->dump( $child ) : $child->id;
		}
		return $node->rule_name . '(' . implode( ',', $children ) . ')';
	}
}
