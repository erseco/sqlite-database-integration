<?php

/**
 * A parser grammar.
 *
 * This class represents a parser grammar that can be consumed by WP_Parser.
 * It loads a compressed grammar from a PHP array, inflates it to an internal
 * representation, and selects the branches of a rule that a token can start.
 *
 * @TODO: Add more details about the grammar implementation.
 *
 * @access private
 */
class WP_Parser_Grammar {
	/**
	 * ID for a special grammar rule that represents an empty "ε" (epsilon) rule.
	 *
	 * An "ε" rule in a grammar is a rule that matches an empty input of 0 bytes.
	 * It can be used to represent optional grammar productions, and it is helpful
	 * for expanding 0-or-1, 0-or-more, and 1-or-more quantifiers into simple rules.
	 *
	 * @TODO Investigate whether we can prevent possible conflict with a token ID.
	 *       The MySQL grammar doesn't define a token with ID "0", but generally
	 *       token IDs are not guaranteed to always satisfy this condition.
	 */
	const EMPTY_RULE_ID = 0;

	/**
	 * @TODO: Review and document these properties and their visibility.
	 */
	public $rules;
	public $rule_names;
	public $fragment_ids;
	public $lowest_non_terminal_id;
	public $highest_terminal_id;

	/**
	 * Map each repetition fragment to its item rule ID and whether it allows zero items.
	 *
	 * @var array<int, array{int, bool}>
	 */
	public $repetitions = array();

	/**
	 * Branches that can match when a token comes next, by rule ID and token ID.
	 *
	 * This is filled on demand by "get_branches()". A process needs only a small
	 * part of all the combinations.
	 *
	 * @var array<int, array<int, array<int, int[]>>>
	 */
	public $branches_by_token = array();

	public function __construct( array $rules ) {
		$this->inflate( $rules );
	}

	public function get_rule_name( $rule_id ) {
		return $this->rule_names[ $rule_id ];
	}

	public function get_rule_id( $rule_name ) {
		return array_search( $rule_name, $this->rule_names, true );
	}

	/**
	 * Get the branches of a rule that can match when the given token comes next.
	 *
	 * A branch is left out when its first symbol is another token, or a rule that
	 * has no branch for the token. The parser would try such a branch and fail.
	 * The order of the branches is preserved.
	 *
	 * @param  int $rule_id  The ID of a non-terminal rule.
	 * @param  int $token_id The ID of the next token.
	 * @return array<int, int[]> The branches that can match.
	 */
	public function get_branches( $rule_id, $token_id ): array {
		if ( isset( $this->branches_by_token[ $rule_id ][ $token_id ] ) ) {
			return $this->branches_by_token[ $rule_id ][ $token_id ];
		}

		$branches = array();
		foreach ( $this->rules[ $rule_id ] as $branch ) {
			$first_id = $branch[0];
			if (
				$first_id === $token_id
				|| self::EMPTY_RULE_ID === $first_id
				|| ( $first_id > $this->highest_terminal_id && $this->get_branches( $first_id, $token_id ) )
			) {
				$branches[] = $branch;
			}
		}

		$this->branches_by_token[ $rule_id ][ $token_id ] = $branches;
		return $branches;
	}

	/**
	 * Inflate the grammar to an internal representation optimized for parsing.
	 *
	 * The input grammar is a compressed PHP array to minimize the file size.
	 * Every rule and token in the compressed grammar is encoded as an integer.
	 */
	private function inflate( $grammar ) {
		$this->lowest_non_terminal_id = $grammar['rules_offset'];
		$this->highest_terminal_id    = $this->lowest_non_terminal_id - 1;

		foreach ( $grammar['rules_names'] as $rule_index => $rule_name ) {
			$this->rule_names[ $rule_index + $grammar['rules_offset'] ] = $rule_name;
			$this->rules[ $rule_index + $grammar['rules_offset'] ]      = array();

			/**
			 * Treat all intermediate rules as fragments to inline before returning
			 * the final parse tree to the API consumer.
			 *
			 * The original grammar was too difficult to parse with rules like:
			 *
			 *    query ::= EOF | ((simpleStatement | beginWork) ((SEMICOLON_SYMBOL EOF?) | EOF))
			 *
			 * We've factored rule fragments, such as `EOF?`, into separate rules, such as `%EOF_zero_or_one`.
			 * This is super useful for parsing, but it limits the API consumer's ability to
			 * reason about the parse tree.
			 *
			 * Fragments are intermediate rules that are not part of the original grammar.
			 * They are prefixed with a "%" to be distinguished from the original rules.
			 */
			if ( '%' === $rule_name[0] ) {
				$this->fragment_ids[ $rule_index + $grammar['rules_offset'] ] = true;
			}
		}

		$this->rules = array();
		foreach ( $grammar['grammar'] as $rule_index => $branches ) {
			$rule_id                 = $rule_index + $grammar['rules_offset'];
			$this->rules[ $rule_id ] = $branches;

			// Recognize the expansions of X+ and X* from convert-grammar.php.
			if ( isset( $this->fragment_ids[ $rule_id ] ) && ( $branches[0][1] ?? null ) === $rule_id ) {
				$item_id      = $branches[0][0];
				$one_or_more  = array( array( $item_id, $rule_id ), array( $item_id ) );
				$zero_or_more = array_merge( $one_or_more, array( array( self::EMPTY_RULE_ID ) ) );
				if ( $branches === $one_or_more || $branches === $zero_or_more ) {
					$this->repetitions[ $rule_id ] = array( $item_id, $branches === $zero_or_more );
				}
			}
		}
	}
}
