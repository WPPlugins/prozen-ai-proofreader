<?php
/**
 * The prompt sent to the AI: editable rules + protected words + a fixed technical part.
 *
 * The prompt is in English for every language: models understand English instructions
 * well, and the language-specific rules tell them what to do with the text.
 *
 * @package Prozen_AI_Proofreader
 */

defined( 'ABSPATH' ) || exit;

/**
 * Default general proofreading rules (editable on the settings page).
 *
 * @return string
 */
function prozen_aip_default_general_prompt() {
	$text = implode(
		"\n",
		array(
			'You are a meticulous, careful proofreader. Find ONLY real errors and return point fixes.',
			'Fix: spelling and typos, punctuation, grammar (agreement, cases, extra or missing words), and from style only the gross: a word repeated twice in a row, obvious tautology, wrong word usage.',
			'Do NOT: rewrite sentences; change style, tone, word order, vocabulary, terms, names, titles of works, quotes, numbers, links or code; touch unfamiliar words, abbreviations, brand names, identifiers and codes (if a word looks unfamiliar, assume it is correct).',
			'Delete a word only if it is an obvious accidental duplicate. If in doubt, leave it alone.',
			'Treat the post title and excerpt as headings or short summaries, not as sentences: do not add a final period or turn them into full sentences, and change capitalization only when it is clearly a mistake.',
			'Work in the language of the text.',
		)
	);
	return $text;
}

/**
 * Language-specific rule templates. Keys are short language codes.
 *
 * @return array Map of code => array( 'label' => string, 'text' => string ).
 */
function prozen_aip_language_presets() {
	$en = implode(
		"\n",
		array(
			'- Keep the spelling variant used in the text (American or British); never convert between them.',
			'- Fix clear homophone and word-form mistakes: their/there/they\'re, its/it\'s, your/you\'re, then/than, affect/effect, a/an, subject-verb agreement.',
			'- Do not add or remove the serial (Oxford) comma, and do not change quotation marks, dashes or hyphenation unless clearly wrong.',
			'- Do not change the capitalization of brand names, product names and acronyms (for example iPhone, WordPress, CTR).',
			'- Leave informal wording, contractions, slang and deliberate sentence fragments as they are.',
		)
	);

	$ru = implode(
		"\n",
		array(
			'- Keep the letters "ё" and "е" exactly as written in the source: never replace "ё" with "е" and never add "ё" where the text uses "е".',
			'- Do not change quotation marks («ёлочки», „лапки“ or straight quotes " ") and do not swap hyphens and dashes.',
			'- Latin-script terms, abbreviations and identifiers (for example erid, CTR, SEO) are usually correct: do not touch them.',
			'- Check commas before "что", "чтобы", "который", "потому что" and around participial and adverbial phrases, but do not add commas in doubtful cases.',
			'- Leave informal wording, slang and deliberate stylistic choices; fix only clear spelling, punctuation and agreement errors.',
		)
	);

		$es = implode(
			"\n",
			array(
				'- Respect regional variations (Spain and Latin America): never convert between valid regional vocabulary or grammar (for example ordenador/computadora, coche/auto).',
				'- Fix clear spelling and homophone errors: b/v (tubo/tuvo), silent h (echo/hecho, haber/a ver, haya/halla), and missing or misplaced accents (tildes: tú/tu, él/el, por qué/porque).',
				'- Do not enforce obsolete accents removed by the RAE (such as solo, guion, or demonstratives este/aquel).',
				'- Check inverted opening punctuation (¿, ¡) and gender/number agreement, but do not change quotation marks or dashes unless clearly malformed.',
				'- Remember that days of the week, months, and nationalities are lowercase in Spanish; leave brand names, acronyms, and technical terms untouched.',
			)
		);

		$presets = array(
			'en' => array(
				'label' => 'English',
				'text'  => $en,
			),
			'es' => array(
				'label' => 'Spanish',
				'text'  => $es,
			),
			'ru' => array(
				'label' => 'Russian',
				'text'  => $ru,
			),
		);
		return apply_filters( 'prozen_aip_language_presets', $presets );
	}

	/**
	 * Preset code that matches the site language (Settings > General).
	 *
	 * @return string
	 */
	function prozen_aip_site_language_key() {
		$locale = (string) get_locale();
		$key    = 'en';
		if ( 0 === strpos( $locale, 'ru' ) ) {
			$key = 'ru';
		} elseif ( 0 === strpos( $locale, 'es' ) ) {
			$key = 'es';
		}
		$key    = (string) apply_filters( 'prozen_aip_site_language_key', $key, $locale );
		$presets = prozen_aip_language_presets();
		return isset( $presets[ $key ] ) ? $key : 'en';
	}

/**
 * General rules in use: saved text, or the default.
 *
 * @return string
 */
function prozen_aip_get_general_prompt() {
	$s    = prozen_aip_get_settings();
	$text = trim( (string) $s['prompt_general'] );
	return '' !== $text ? $text : prozen_aip_default_general_prompt();
}

/**
 * Language rules in use: saved text, or the template for the site language.
 *
 * @return string
 */
function prozen_aip_get_language_prompt() {
	$s    = prozen_aip_get_settings();
	$text = trim( (string) $s['prompt_language'] );
	if ( '' !== $text ) {
		return $text;
	}
	$presets = prozen_aip_language_presets();
	$key     = prozen_aip_site_language_key();
	return isset( $presets[ $key ]['text'] ) ? trim( $presets[ $key ]['text'] ) : '';
}

/**
 * Protected words: one per line in the settings.
 *
 * @return string[]
 */
function prozen_aip_get_protected_words() {
	$s     = prozen_aip_get_settings();
	$lines = preg_split( '/\r\n|\r|\n/', (string) $s['protected_words'] );
	$out   = array();
	foreach ( $lines as $line ) {
		$word = trim( $line );
		if ( '' !== $word && ! in_array( $word, $out, true ) ) {
			$out[] = $word;
		}
		if ( count( $out ) >= 200 ) {
			break;
		}
	}
	return $out;
}

/**
 * The fixed technical part: how the AI must format its answer.
 *
 * @param string $mode 'manual' (copy to a chat), 'text' (API, plain text) or 'schema' (API, JSON by schema).
 * @return string
 */
function prozen_aip_format_instructions( $mode ) {
	$o = "\u{27E6}";
	$c = "\u{27E7}";

	if ( 'schema' === $mode ) {
		return 'Return JSON only. For every error add an item to "fixes" with these fields: '
			. 'ref (the text fragment label without brackets, exactly as given; for example b7-3f9a, title-3f9a); '
			. 'original (ONLY the word or words that must change, copied character by character from the text; if one word is wrong, this is that single word and never the whole phrase); '
			. 'replacement (the corrected fragment; empty only to delete an accidental duplicate); '
			. 'context (4-8 words around the error that include the original, copied character by character: the neighbouring words belong here, not into original); '
			. 'type (one of spelling, grammar, punctuation, obvious_style). '
			. 'Report only errors that really exist in the text and never invent, reconstruct or guess a fragment. '
			. 'Example answer for the text "[[b7-3f9a]] we was happy yesterday": {"fixes":[{"ref":"b7-3f9a","original":"was","replacement":"were","context":"we was happy yesterday","type":"grammar"}]}. '
			. 'If there are no errors return {"fixes":[]}.';
	}

	$example = "{$o}FIX ref=b7-3f9a type=spelling{$c}\n{$o}CTX{$c}we are planning to meet next mounth\n{$o}OLD{$c}mounth\n{$o}NEW{$c}month\n{$o}END{$c}\n"
		. "{$o}FIX ref=b7-3f9a type=punctuation{$c}\n{$o}CTX{$c}However we decided to wait\n{$o}OLD{$c}However we\n{$o}NEW{$c}However, we\n{$o}END{$c}";

	if ( 'manual' === $mode ) {
		$lead  = "Answer format: ONE code block (three backticks) that contains only the fixes in this form, with no explanations:\n\n";
		$lead .= "{$o}DOC{$c}" . '{{DOC_ID}}' . "\n" . $example;
		$rules = array(
			"The first line {$o}DOC{$c} with the identifier is copied as is. If there are no errors, the answer consists of only this line.",
			"One {$o}FIX{$c} ... {$o}END{$c} per fix. Write the {$o} {$c} brackets and the words FIX, CTX, OLD, NEW, END exactly as shown.",
		);
	} else {
		$lead  = "Answer with plain text only: no explanations and no code block. For every error write one block in this form:\n\n" . $example;
		$rules = array(
			"One {$o}FIX{$c} ... {$o}END{$c} per fix. Write the {$o} {$c} brackets and the words FIX, CTX, OLD, NEW, END exactly as shown.",
			"If there are no errors, answer with the single line {$o}DOC{$c}none.",
		);
	}

	$rules = array_merge(
		$rules,
		array(
			'ref: the fragment label without the [[ ]] brackets, exactly as in the text.',
			'type: spelling, grammar, punctuation or obvious_style.',
			'OLD: ONLY the word or words that must change, copied from the text CHARACTER BY CHARACTER. If one word is wrong, OLD is that single word: the neighbouring words belong to CTX, never to OLD. For a missing comma, include the neighbouring word in OLD.',
			'Report only errors that really exist in the text. Never invent, reconstruct or guess a fragment that is not there.',
			'NEW: the corrected OLD. To delete an obviously duplicated word, leave NEW empty.',
			'CTX: 4-8 words around the error, including OLD, copied character by character. Required if the fragment may repeat in the block.',
			'Do not escape the text inside the fields or wrap it in quotes: write the characters < > & " as they are.',
		)
	);

	$wrong = "Wrong (OLD holds the whole phrase, although only one word changes):\n{$o}OLD{$c}we was happy yesterday\n{$o}NEW{$c}we were happy yesterday\n"
		. "Right (OLD is the single word, the phrase goes to CTX):\n{$o}CTX{$c}we was happy yesterday\n{$o}OLD{$c}was\n{$o}NEW{$c}were";

	return $lead . "\n\nRules:\n- " . implode( "\n- ", $rules ) . "\n\n" . $wrong;
}

/**
 * Build the complete prompt.
 *
 * @param string $mode 'manual', 'text' or 'schema'.
 * @return string
 */
function prozen_aip_build_prompt( $mode ) {
	$parts   = array();
	$parts[] = prozen_aip_get_general_prompt();
	$parts[] = 'The article is split into text fragments; each fragment starts with a label like [[b7-3f9a]]. A label that starts with title- marks the post title, and a label that starts with excerpt- marks the post excerpt. A long fragment may arrive in several parts, each starting with the same label; treat them as one continuous text.';
	$parts[] = 'For the post title and excerpt, do not add a final period, do not turn them into full sentences, and change capitalization only when it is clearly a mistake.';

	$language = prozen_aip_get_language_prompt();
	if ( '' !== $language ) {
		$parts[] = "Language-specific rules:\n" . $language;
	}

	$words = prozen_aip_get_protected_words();
	if ( $words ) {
		$parts[] = 'Protected words and terms (they are always correct; never change them in any way): ' . implode( ', ', $words ) . '.';
	}

	$parts[] = prozen_aip_format_instructions( $mode );

	return (string) apply_filters( 'prozen_aip_prompt', implode( "\n\n", $parts ), $mode );
}
