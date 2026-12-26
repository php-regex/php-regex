<?php

declare(strict_types=1);

/*
 * This file is part of the PHPRegex package.
 *
 * (c) Younes ENNAJI <younes.ennaji.pro@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

/**
 * Pattern bodies (no delimiters) the twin is compared to the original on,
 * beside the repository's corpora. Delimiter when re-wrapping: '/'.
 *
 * @return list<string>
 */
function corpus(): array
{
	return [
		// literals and concatenation
		'a',
		'ab',
		'a\\.b',
		// alternation, including empty branches
		'a|b',
		'a|',
		'|a',
		'a||b',
		// capturing groups
		'(a)',
		'(a)(b)',
		'((a))',
		'(?<name>a)',
		"(?'name'a)",
		'(?:a)',
		'(?i:a)',
		'(?i)',
		'(?|a|(b))',
		// a branch reset of one branch: one set of groups to intersect,
		// which PHP 7.4's array_intersect_key() refuses
		'(?|(a))',
		'x(?|(\\d+))y',
		'(?>a+)',
		'()',
		// quantifiers, all four families and their lazy/possessive forms
		'a?',
		'a??',
		'a?+',
		'a*',
		'a*?',
		'a*+',
		'a+',
		'a+?',
		'a++',
		'a{2}',
		'a{2,}',
		'a{2,4}',
		'a{2,4}?',
		'a{2,4}+',
		'(ab)+',
		'[ab]+',
		// character classes
		'[abc]',
		'[^abc]',
		'[a-z]',
		'[-a]',
		'[a-]',
		'[]]',
		'[^]]',
		'[a\\-z]',
		'[[:digit:]]',
		'[[:^alpha:]]',
		'[\\d-\\w]',
		'[a-c\\dx]',
		// escapes and types
		'\\d',
		'\\D',
		'\\w',
		'\\s',
		'\\h',
		'\\v',
		'\\R',
		'\\N',
		'\\p{L}',
		'\\P{L}',
		'\\p{Greek}',
		'\\x41',
		'\\x{1F600}',
		'\\101',
		'\\n',
		'\\t',
		'\\cA',
		// anchors and specials
		'^a$',
		'\\b',
		'\\B',
		'\\A',
		'\\z',
		'\\Z',
		'\\G',
		'\\K',
		// assertions
		'(?=a)',
		'(?!a)',
		'(?<=a)',
		'(?<!a)',
		'a(?=b)c',
		// conditions
		'(?(1)a|b)',
		'(?(1)a)',
		'(?(<n>)a|b)',
		"(?('n')a|b)",
		'(?(?=a)a|b)',
		'(?(R)a|b)',
		'(?(DEFINE)a)',
		'(?(VERSION>=10.4)a|b)',
		// comments and marks
		'(?#comment)',
		'(*:markname)',
		// backreferences and friends — where the 2017 grammar is blind
		'(a)\\1',
		'\\g{1}',
		'\\g1',
		'\\g{-1}',
		'\\k<n>',
		"\\k'n'",
		'(?P=n)',
		// literal-mode and verbs — unsupported by the Hoa grammar
		'\\Qa.b\\E',
		'(*PRUNE)',
		'(*SKIP)',
		'(*FAIL)',
		'(*ACCEPT)',
		'(?C1)',
		'\\g<name>',
		"\\g'name'",
		'(?+1)',
		// modern syntax
		'(?<name>a)\\k<name>',
		'[\\p{L}]',
		'(?n)',
		'(?J)',
		'(*SCRIPT_RUN:a)',
		// alpha assertions and the start-of-pattern settings
		'(*pla:a)(a)',
		'(*positive_lookahead:a)',
		'(*nla:a)',
		'(*plb:a)',
		'(*nlb:a)',
		'(*napla:a)',
		'(*naplb:a)',
		'(*atomic:a)',
		'(*sr:a)',
		'(*asr:a)',
		'(*CRLF)(a)$',
		'(*BSR_ANYCRLF)\\R',
		'(*UTF)(*UCP)(\\d)',
		// brackets a bracket delimiter has to balance
		'a{2}\\{b\\}',
		'[{]\\Q{\\E',
		'[[:word:]]',
		// a group named MARK and sixteen mark verbs: the eighteen types of
		// its key are sorted by a comparator that ties, and PHP 7.4's sort
		// does not keep the order of the items it ties
		'(?<MARK>a)?(?:(*MARK:m0)x|(*MARK:m1)x|(*MARK:m2)x|(*MARK:m3)x|(*MARK:m4)x|(*MARK:m5)x|(*MARK:m6)x|(*MARK:m7)x|(*MARK:m8)x|(*MARK:m9)x|(*MARK:m10)x|(*MARK:m11)x|(*MARK:m12)x|(*MARK:m13)x|(*MARK:m14)x|(*MARK:m15)x)',
	];
}
