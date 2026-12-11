/**
 * Permalink helpers for the editor URL checks.
 *
 * The server's URL length check counts get_permalink(), where the static parts
 * of the address keep their characters and slugs stay percent-encoded. Editors
 * show the same URL decoded, which is right for reading and for keyword
 * matching but counts differently, so both forms are built here.
 *
 * @since x.x.x
 */

const SLUG_PLACEHOLDER = /%(?:postname|pagename)%/;

/**
 * Decode `%XX` escapes and leave anything that does not decode as it is.
 *
 * @since x.x.x
 * @param {string} value URL or URL part.
 * @return {string} Decoded value.
 */
export const decodeEscapes = ( value = '' ) =>
	value.replace( /(?:%[0-9a-f]{2})+/gi, ( escapes ) => {
		try {
			return decodeURIComponent( escapes );
		} catch ( error ) {
			return escapes;
		}
	} );

/**
 * A slug the way sanitize_title() stores it: non-ASCII characters
 * percent-encoded, escapes already there left as they are.
 *
 * @since x.x.x
 * @param {string} slug Slug, saved or as typed.
 * @return {string} Encoded slug.
 */
export const encodeSlug = ( slug = '' ) =>
	// remove_accents() turns ß into s, which the editor's cleanForSlug() keeps.
	slug.replace( /ß/g, 's' ).replace( /[^\x00-\x7f]/gu, ( character ) =>
		encodeURIComponent( character ).toLowerCase()
	);

/**
 * Put a slug into a permalink template.
 *
 * @since x.x.x
 * @param {string} template Template with %postname% or %pagename%.
 * @param {string} slug     Encoded slug.
 * @return {string} URL, or empty when the template has no slug placeholder.
 */
export const fillTemplate = ( template = '', slug = '' ) =>
	SLUG_PLACEHOLDER.test( template )
		? template.replace( SLUG_PLACEHOLDER, slug )
		: '';

/**
 * The Classic Editor URL as get_permalink() writes it.
 *
 * Read from the data SureRank adds to the slug box, which WordPress rebuilds
 * after every slug edit, so it holds the encoded template and slug of what the
 * box shows.
 *
 * @since x.x.x
 * @param {Document} doc Document holding the slug box.
 * @return {string} URL, or empty when the box carries no template.
 */
export const classicServerPermalink = ( doc = document ) => {
	const data = doc.getElementById( 'surerank-encoded-permalink' )?.dataset;

	return data?.slug ? fillTemplate( data.template, data.slug ) : '';
};

/**
 * A permalink template made from a saved link.
 *
 * The slug is found by its position in the editor's template, not by its text,
 * since the same word can also be a parent, a category or a fixed part of the
 * permalink structure. Every other path segment is taken from the saved link,
 * which has the parents encoded the way get_permalink() writes them.
 *
 * @since x.x.x
 * @param {string} link           Saved permalink.
 * @param {string} editorTemplate permalink_template from the editor, describing the same saved post.
 * @return {string} Template, or empty when the two do not line up.
 */
export const templateFromLink = ( link = '', editorTemplate = '' ) => {
	const split = ( url ) => {
		const at = url.indexOf( '/', url.indexOf( '//' ) + 2 );
		return at < 0 ? [ url, [] ] : [ url.slice( 0, at ), url.slice( at ).split( '/' ) ];
	};
	const [ linkOrigin, linkParts ] = split( link );
	const [ templateOrigin, templateParts ] = split( editorTemplate );
	const slugAt = templateParts.findIndex( ( part ) =>
		SLUG_PLACEHOLDER.test( part )
	);

	if (
		slugAt < 0 ||
		linkOrigin !== templateOrigin ||
		linkParts.length !== templateParts.length
	) {
		return '';
	}

	linkParts[ slugAt ] = templateParts[ slugAt ];

	return linkOrigin + linkParts.join( '/' );
};

/**
 * The Block Editor URL as get_permalink() writes it.
 *
 * A published or private post already has it: `link` comes from the server
 * and is refreshed on every save, a parent change included. While its slug is
 * being edited, the parent path is taken from that link, which is encoded and
 * current, and only the slug is replaced. A draft, pending or scheduled post
 * has `?p=ID` as its link, so it is built from a template instead: the
 * encoded one the server sent while it still describes the same parents
 * (core decodes them once in the editor's template), else the editor's own.
 * An unsaved slug is kept raw by the editor, so it is encoded.
 *
 * The template the server adds to the REST response comes first: it mirrors
 * the server's own URL check (front page included) and is refreshed on every
 * save. The rest covers a response without it.
 *
 * A parent changed and not saved yet is not in any of these until save, the
 * same as the permalink WordPress shows in the editor.
 *
 * @since x.x.x
 * @param {Object}  args                 Values from the editor.
 * @param {string}  args.link            Saved permalink from the server.
 * @param {boolean} args.linkIsFull      Whether that link is the full permalink (published or private).
 * @param {string}  args.savedSlug       Saved slug, encoded as stored.
 * @param {string}  args.editorTemplate  permalink_template from the editor.
 * @param {string}  args.encodedTemplate Template the server sent, encoded.
 * @param {string}  args.serverTemplate  Template from the server's REST response, mirroring its URL check.
 * @param {string}  args.postName        Slug from the editor, saved or as typed.
 * @return {string} URL, or empty when there is nothing to build it from.
 */
export const blockServerPermalink = ( {
	serverTemplate = '',
	link = '',
	linkIsFull = false,
	savedSlug = '',
	editorTemplate = '',
	encodedTemplate = '',
	postName = '',
} = {} ) => {
	const fromServer =
		serverTemplate && postName
			? fillTemplate( serverTemplate, encodeSlug( postName ) )
			: '';

	if ( fromServer ) {
		return fromServer;
	}

	if ( linkIsFull && link && ( ! postName || postName === savedSlug ) ) {
		return link;
	}

	const savedTemplate = linkIsFull
		? templateFromLink( link, editorTemplate )
		: '';
	let template = savedTemplate;

	if ( ! template ) {
		template =
			encodedTemplate &&
			decodeEscapes( encodedTemplate ) === editorTemplate
				? encodedTemplate
				: editorTemplate;
	}

	return postName ? fillTemplate( template, encodeSlug( postName ) ) : '';
};

/**
 * The URL the page checks (length, relative links) use: the one the server
 * counts when the editor has it, else the one the editor shows.
 *
 * The keyword check keeps the shown, decoded URL, so a keyword in another
 * script still matches.
 *
 * @since x.x.x
 * @param {Object} snapshot Editor data from getEditorData().
 * @return {string} URL.
 */
export const pageCheckUrl = ( snapshot ) =>
	snapshot?.serverPermalink || snapshot?.permalink || '';
