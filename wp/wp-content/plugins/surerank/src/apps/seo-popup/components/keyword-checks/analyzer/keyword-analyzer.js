import { __, sprintf } from '@wordpress/i18n';
import { cleanForSlug } from '@wordpress/url';
import { createCheck } from '@SeoPopup/components/page-seo-checks/analyzer/content-checks';
import { decodeEscapes } from '@SeoPopup/modal/permalink';

/**
 * Build a case-insensitive regex that matches the given fragment as a whole word.
 *
 * Unlike \b, this also works when the keyword starts or ends with punctuation
 * (for example "D.O.P."), and accented letters count as letters. Keep it in sync
 * with Utils::whole_word_pattern() in inc/analyzer/utils.php.
 *
 * @param {string} fragment - Regex fragment with special characters escaped.
 * @return {RegExp} Whole word regex.
 */
const wholeWordRegExp = ( fragment ) =>
	new RegExp(
		`(?:^|[^\\p{L}\\p{M}\\p{N}_])${ fragment }(?![\\p{L}\\p{M}\\p{N}_])`,
		'iu'
	);

// Helper function to check if keyword exists in text as a whole word (case-insensitive)
const keywordExistsInText = ( text, keyword ) => {
	// Surrounding spaces (for example while typing) are not part of the whole word.
	const trimmedKeyword = keyword ? keyword.trim() : '';
	if ( ! text || ! trimmedKeyword ) {
		return false;
	}

	const escaped = trimmedKeyword.replace( /[.*+?^${}()|[\]\\]/g, '\\$&' );
	return wholeWordRegExp( escaped ).test( text );
};

/**
 * Normalize text by removing diacritical marks and converting to lowercase.
 * e.g., "phronèsis" becomes "phronesis".
 *
 * @param {string} text - Text to normalize.
 * @return {string} Normalized text.
 */
const normalizeText = ( text ) => {
	if ( ! text ) {
		return '';
	}
	// NFD decomposes characters into base char + combining marks,
	// then we strip all combining diacritical marks.
	return text
		.normalize( 'NFD' )
		.replace(
			/[\u0300-\u036f\u1AB0-\u1AFF\u1DC0-\u1DFF\u20D0-\u20FF\uFE20-\uFE2F]/g,
			''
		)
		.toLowerCase();
};

/**
 * Check if keyword matches text using flexible, accent-insensitive comparison.
 *
 * Handles:
 * - Diacritics/accents (phronèsis matches phronesis)
 * - Compound word spacing (house keeper matches housekeeper)
 * - Phrase variations with inserted words (presentatie geven matches presentatie te geven)
 *
 * @param {string} text    - Text to search in.
 * @param {string} keyword - Keyword to search for.
 * @return {boolean} True if keyword matches text using flexible rules.
 */
const keywordMatchesFlexible = ( text, keyword ) => {
	// Surrounding spaces (for example while typing) are not part of the whole word.
	const trimmedKeyword = keyword ? keyword.trim() : '';
	if ( ! text || ! trimmedKeyword ) {
		return false;
	}

	const normalizedText = normalizeText( text );
	const normalizedKeyword = normalizeText( trimmedKeyword );

	// Direct match after diacritics normalization (whole word only).
	const escapedNormalized = normalizedKeyword.replace(
		/[.*+?^${}()|[\]\\]/g,
		'\\$&'
	);
	if ( wholeWordRegExp( escapedNormalized ).test( normalizedText ) ) {
		return true;
	}

	const keywordWords = normalizedKeyword
		.trim()
		.split( /\s+/ )
		.filter( Boolean );

	if ( keywordWords.length > 1 ) {
		// Compound word matching: "house keeper" keyword matches "housekeeper" in text.
		const keywordNoSpaces = keywordWords.join( '' );
		const escapedCompound = keywordNoSpaces.replace(
			/[.*+?^${}()|[\]\\]/g,
			'\\$&'
		);
		if ( wholeWordRegExp( escapedCompound ).test( normalizedText ) ) {
			return true;
		}

		// Sequential word matching with up to 1 optional intervening word.
		// e.g., "presentatie geven" matches "presentatie te geven".
		const escapedWords = keywordWords.map( ( w ) =>
			w.replace( /[.*+?^${}()|[\]\\]/g, '\\$&' )
		);
		const pattern = escapedWords.join( '\\s+(?:\\S+\\s+){0,1}' );
		if ( wholeWordRegExp( pattern ).test( normalizedText ) ) {
			return true;
		}
	}

	return false;
};

export const checkKeywordInTitle = ( title, keyword ) => {
	if ( ! keyword ) {
		return createCheck( {
			id: 'keyword_in_title',
			title: __( 'No focus keyword set to analyze title.', 'surerank' ),
			status: 'suggestion',
			type: 'keyword',
		} );
	}

	if ( ! title ) {
		return createCheck( {
			id: 'keyword_in_title',
			title: __( 'No SEO title found to analyze.', 'surerank' ),
			status: 'warning',
			type: 'keyword',
		} );
	}

	if (
		keywordExistsInText( title, keyword ) ||
		keywordMatchesFlexible( title, keyword )
	) {
		return createCheck( {
			id: 'keyword_in_title',
			title: sprintf(
				/* translators: %s: focus keyword */
				__( 'Focus keyword "%s" found in SEO title.', 'surerank' ),
				keyword
			),
			status: 'success',
			type: 'keyword',
		} );
	}

	return createCheck( {
		id: 'keyword_in_title',
		title: sprintf(
			/* translators: %s: focus keyword */
			__( 'Focus keyword "%s" not found in SEO title.', 'surerank' ),
			keyword
		),
		status: 'warning',
		type: 'keyword',
	} );
};

export const checkKeywordInDescription = ( description, keyword ) => {
	if ( ! keyword ) {
		return createCheck( {
			id: 'keyword_in_description',
			title: __(
				'No focus keyword set to analyze meta description.',
				'surerank'
			),
			status: 'suggestion',
			type: 'keyword',
		} );
	}

	if ( ! description ) {
		return createCheck( {
			id: 'keyword_in_description',
			title: __( 'No meta description found to analyze.', 'surerank' ),
			status: 'warning',
			type: 'keyword',
		} );
	}

	if (
		keywordExistsInText( description, keyword ) ||
		keywordMatchesFlexible( description, keyword )
	) {
		return createCheck( {
			id: 'keyword_in_description',
			title: sprintf(
				/* translators: %s: focus keyword */
				__(
					'Focus keyword "%s" found in meta description.',
					'surerank'
				),
				keyword
			),
			status: 'success',
			type: 'keyword',
		} );
	}

	return createCheck( {
		id: 'keyword_in_description',
		title: sprintf(
			/* translators: %s: focus keyword */
			__(
				'Focus keyword "%s" not found in meta description.',
				'surerank'
			),
			keyword
		),
		status: 'warning',
		type: 'keyword',
	} );
};

export const checkKeywordInUrl = ( url, keyword ) => {
	if ( ! keyword ) {
		return createCheck( {
			id: 'keyword_in_url',
			title: __( 'No focus keyword set to analyze URL.', 'surerank' ),
			status: 'suggestion',
			type: 'keyword',
		} );
	}

	if ( ! url ) {
		return createCheck( {
			id: 'keyword_in_url',
			title: __( 'No URL found to analyze.', 'surerank' ),
			status: 'warning',
			type: 'keyword',
		} );
	}

	// Convert keyword to URL-friendly format (lowercase, spaces to hyphens)
	const urlFriendlyKeyword = keyword.toLowerCase().replace( /\s+/g, '-' );
	const urlLower = url.toLowerCase();

	// A slug drops punctuation and accents, so also look for the keyword the way
	// WordPress turns it into a slug, against the decoded URL.
	const keywordAsSlug = cleanForSlug( keyword ).replace( /-/g, ' ' );
	const urlAsWords = decodeEscapes( url ).replace( /-/g, ' ' );

	// cleanForSlug() also drops combining marks, such as Hindi vowel signs,
	// which WordPress keeps in the slug. So also compare the keyword with only
	// its punctuation removed.
	const keywordWithMarks = keyword
		.replace( /[^\p{L}\p{M}\p{N}\s_-]+/gu, '' )
		.replace( /-/g, ' ' )
		.trim();

	if (
		urlLower.includes( urlFriendlyKeyword ) ||
		keywordExistsInText( url, keyword ) ||
		keywordMatchesFlexible( url, keyword ) ||
		keywordMatchesFlexible( url.replace( /-/g, ' ' ), keyword ) ||
		keywordMatchesFlexible( urlAsWords, keywordAsSlug ) ||
		keywordMatchesFlexible( urlAsWords, keywordWithMarks )
	) {
		return createCheck( {
			id: 'keyword_in_url',
			title: sprintf(
				/* translators: %s: focus keyword */
				__( 'Focus keyword "%s" found in URL.', 'surerank' ),
				keyword
			),
			status: 'success',
			type: 'keyword',
		} );
	}

	return createCheck( {
		id: 'keyword_in_url',
		title: sprintf(
			/* translators: %s: focus keyword */
			__( 'Focus keyword "%s" not found in URL.', 'surerank' ),
			keyword
		),
		status: 'warning',
		type: 'keyword',
	} );
};

export const checkKeywordInContent = ( content, keyword ) => {
	if ( ! keyword ) {
		return createCheck( {
			id: 'keyword_in_content',
			title: __( 'No focus keyword set to analyze content.', 'surerank' ),
			status: 'suggestion',
			type: 'keyword',
		} );
	}

	if ( ! content ) {
		return createCheck( {
			id: 'keyword_in_content',
			title: __( 'No content found to analyze.', 'surerank' ),
			status: 'warning',
			type: 'keyword',
		} );
	}

	// Clean content of HTML tags for better analysis
	const cleanContent = content
		.replace( /<[^>]*>/g, ' ' )
		.replace( /\s+/g, ' ' )
		.trim();

	if (
		keywordExistsInText( cleanContent, keyword ) ||
		keywordMatchesFlexible( cleanContent, keyword )
	) {
		return createCheck( {
			id: 'keyword_in_content',
			title: sprintf(
				/* translators: %s: focus keyword */
				__( 'Focus keyword "%s" found in content.', 'surerank' ),
				keyword
			),
			status: 'success',
			type: 'keyword',
		} );
	}

	return createCheck( {
		id: 'keyword_in_content',
		title: sprintf(
			/* translators: %s: focus keyword */
			__( 'Focus keyword "%s" not found in content.', 'surerank' ),
			keyword
		),
		status: 'warning',
		type: 'keyword',
	} );
};
