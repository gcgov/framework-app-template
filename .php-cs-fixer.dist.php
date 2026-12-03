<?php

declare(strict_types=1);

/**
 * Deliberately minimal ruleset codifying the automatable subset of the existing house
 * style (hard tabs, K&R braces, catch on its own line). Every rule here was adopted only
 * after verifying --dry-run --diff is empty against the untouched tree - see CONTRIBUTING.md
 * for the micro-conventions (spaces inside "expressive" call parens, subscript spaces,
 * aligned assignments) that stay convention-by-review because this fixer can't express them
 * without rewriting code that already follows the style. PSR-12 is deliberately not used:
 * it would rewrite nearly every file and fight the framework's lowercase class-naming
 * convention.
 */

$finder = ( new PhpCsFixer\Finder() )
	->in( __DIR__ . '/app' )
	->in( __DIR__ . '/tests' )
	->append( [ __DIR__ . '/www/index.php' ] )
	//embedded HTML/PHP templates cuddle their continuation keywords
	//(a same-line "} elseif( ... ) {" between two template tags) for readability -
	//a different, deliberate convention from the rest of app/, so views are excluded
	//rather than mis-enforced
	->exclude( 'views' )
	//mimics the real ext-mongodb stub declarations it shims - matches that style, not app/'s
	->notPath( 'Shims/MongoDBShims.php' );

return ( new PhpCsFixer\Config() )
	->setIndent( "\t" )
	->setLineEnding( "\n" )
	->setRules( [
		'encoding'                        => true,
		'full_opening_tag'                => true,
		'line_ending'                     => true,
		'single_blank_line_at_eof'        => true,
		'no_trailing_whitespace'          => true,
		'no_whitespace_in_blank_line'     => true,
		'indentation_type'                => true,
		'lowercase_keywords'              => true,
		'elseif'                          => true,
		'braces_position'                 => [
			'allow_single_line_empty_anonymous_classes' => true,
			'classes_opening_brace'                     => 'same_line',
			'functions_opening_brace'                   => 'same_line',
			'anonymous_functions_opening_brace'          => 'same_line',
			'anonymous_classes_opening_brace'            => 'same_line',
			'control_structures_opening_brace'           => 'same_line',
		],
		'control_structure_continuation_position' => [ 'position' => 'next_line' ],
		//spaces_inside_parentheses is NOT enforced: the house style puts spaces inside
		//"expressive" calls (label( 'Id' )) but not inside declare(), attributes, or simple
		//0/1-arg calls - a distinction this fixer rule can't express (it's all-or-nothing) -
		//so it stays convention-by-review, same as subscript spaces ($_GET[ 'limit' ])
		//align_single_space_minimal's block detection disagrees with the existing hand-aligned
		//assignments often enough (see the adoption-protocol dry-run) that enforcing it would
		//rewrite correctly-aligned code - left as convention-by-review instead, same as the
		//subscript-space micro-convention
		'binary_operator_spaces'          => [ 'default' => null ],
	] )
	->setFinder( $finder );
