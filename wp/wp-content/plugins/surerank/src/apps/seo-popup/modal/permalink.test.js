/* global describe, it, expect, jest */
/**
 * Editor URLs must count the way the server's get_permalink() check does.
 */
jest.mock( '@Global/constants', () => ( { URL_LENGTH: 90 } ), {
	virtual: true,
} );

import {
	blockServerPermalink,
	classicServerPermalink,
	decodeEscapes,
	encodeSlug,
	fillTemplate,
	pageCheckUrl,
	templateFromLink,
} from './permalink';
import { checkUrlLength } from '../components/page-seo-checks/analyzer/content-checks';

const slugBox = ( template, slug ) => {
	document.body.innerHTML = `<span id="editable-post-name-full">${ decodeURIComponent(
		slug
	) }</span><span id="surerank-encoded-permalink" hidden></span>`;
	const data = document.getElementById( 'surerank-encoded-permalink' );
	data.dataset.template = template;
	data.dataset.slug = slug;
	return document;
};

const length = ( url ) => [ ...url ].length;

describe( 'encodeSlug', () => {
	it( 'encodes non-ASCII characters the way sanitize_title() stores them', () => {
		expect( encodeSlug( '旅行' ) ).toBe( '%e6%97%85%e8%a1%8c' );
	} );

	it( 'turns ß into s the way remove_accents() does', () => {
		expect( encodeSlug( 'große' ) ).toBe( 'grose' );
	} );

	it( 'leaves ASCII and existing escapes alone', () => {
		expect( encodeSlug( 'q%3fa-b' ) ).toBe( 'q%3fa-b' );
	} );
} );

describe( 'decodeEscapes', () => {
	it( 'decodes escapes and keeps a slug placeholder intact', () => {
		expect( decodeEscapes( '/%e6%97%85/%pagename%/' ) ).toBe(
			'/旅/%pagename%/'
		);
	} );

	it( 'keeps an escape that does not decode', () => {
		expect( decodeEscapes( '/%e6/' ) ).toBe( '/%e6/' );
	} );
} );

describe( 'fillTemplate', () => {
	it( 'is empty when the template has no slug, such as the front page', () => {
		expect( fillTemplate( 'https://example.test/', 'home' ) ).toBe( '' );
	} );
} );

describe( 'classicServerPermalink', () => {
	it( 'keeps an ASCII escape in the current slug, which the slug box shows decoded', () => {
		const slug = 'q%3fa' + 'a'.repeat( 64 );
		const url = classicServerPermalink(
			slugBox( 'https://example.test/%postname%/', slug )
		);

		expect( url ).toBe( `https://example.test/${ slug }/` );
		// 91 like get_permalink(); the decoded `q?a…` read as 89.
		expect( length( url ) ).toBe( 91 );
		expect( checkUrlLength( url ).status ).toBe( 'warning' );
	} );

	it( 'keeps encoded parent slugs and a raw Unicode permalink base', () => {
		const url = classicServerPermalink(
			slugBox(
				'https://example.test/旅旅/%e8%a6%aa/%pagename%/',
				'%e5%ad%90'
			)
		);

		expect( url ).toBe( 'https://example.test/旅旅/%e8%a6%aa/%e5%ad%90/' );
	} );

	it( 'is empty without the encoded data, so the caller falls back', () => {
		document.body.innerHTML = '';
		expect( classicServerPermalink( document ) ).toBe( '' );
	} );
} );

describe( 'templateFromLink', () => {
	it( 'finds the slug by its position in the template, not by its text', () => {
		// The slug `guide` is also the fixed word after %postname%.
		expect(
			templateFromLink(
				'https://example.test/journal/guide/guide/',
				'https://example.test/journal/%postname%/guide/'
			)
		).toBe( 'https://example.test/journal/%postname%/guide/' );
		// The slug is also a parent's slug.
		expect(
			templateFromLink(
				'https://example.test/a/a/',
				'https://example.test/a/%pagename%/'
			)
		).toBe( 'https://example.test/a/%pagename%/' );
	} );

	it( 'keeps encoded parents from the link and the rest of the slug segment from the template', () => {
		expect(
			templateFromLink(
				'https://example.test/%e6%97%85/old.html',
				'https://example.test/旅/%postname%.html'
			)
		).toBe( 'https://example.test/%e6%97%85/%postname%.html' );
	} );

	it( 'is empty when the two do not line up', () => {
		expect(
			templateFromLink( 'https://example.test/a/b/', 'https://example.test/%postname%/' )
		).toBe( '' );
		expect(
			templateFromLink( 'https://other.test/a/', 'https://example.test/%postname%/' )
		).toBe( '' );
		expect( templateFromLink( 'https://example.test/', 'https://example.test/' ) ).toBe( '' );
	} );
} );

describe( 'blockServerPermalink', () => {
	it( 'uses the template from the server response first, front page included', () => {
		// Utils::get_post_base_url() counts the front page as home/slug/.
		expect(
			blockServerPermalink( {
				serverTemplate: 'https://example.test/%pagename%/',
				link: 'https://example.test/',
				linkIsFull: true,
				savedSlug: 'home',
				postName: 'home',
			} )
		).toBe( 'https://example.test/home/' );
	} );

	it( 'keeps an encoded Unicode parent for a draft from the server template', () => {
		const parent = '%e8%a6%aa'.repeat( 4 );
		expect(
			blockServerPermalink( {
				serverTemplate: `https://example.test/%d0%b1/${ parent }/%pagename%/`,
				link: 'https://example.test/?page_id=5',
				editorTemplate: 'https://example.test/%d0%b1/親親親親/%pagename%/',
				encodedTemplate: 'https://example.test/old/%pagename%/',
				postName: '子',
			} )
		).toBe( `https://example.test/%d0%b1/${ parent }/%e5%ad%90/` );
	} );

	const encoded = 'https://example.test/%e8%a6%aa/%pagename%/';
	const editor = 'https://example.test/親/%pagename%/';
	const tabi = '%e6%97%85'.repeat( 5 );

	it( 'uses the saved link for a published post, which save refreshes after a parent change', () => {
		const link = 'https://example.test/' + '%c3%a9'.repeat( 12 ) + '/child/';
		expect(
			blockServerPermalink( {
				link,
				linkIsFull: true,
				savedSlug: 'child',
				editorTemplate: 'https://example.test/' + 'é'.repeat( 12 ) + '/%pagename%/',
				encodedTemplate: 'https://example.test/ascii-parent/%pagename%/',
				postName: 'child',
			} )
		).toBe( link );
	} );

	it( 'keeps the saved encoded parent when the slug is edited after a saved parent change', () => {
		// Loaded under `old`, moved under five 旅 and saved, then the slug edited.
		const url = blockServerPermalink( {
			link: `https://example.test/${ tabi }/old-slug/`,
			linkIsFull: true,
			savedSlug: 'old-slug',
			editorTemplate: 'https://example.test/旅旅旅旅旅/%pagename%/',
			encodedTemplate: 'https://example.test/old/%pagename%/',
			postName: 'c'.repeat( 30 ),
		} );

		expect( url ).toBe( `https://example.test/${ tabi }/${ 'c'.repeat( 30 ) }/` );
		expect( length( url ) ).toBe( 98 );
		expect( checkUrlLength( url ).status ).toBe( 'warning' );
	} );

	it( 'replaces the slug, not a fixed word after it that reads the same', () => {
		expect(
			blockServerPermalink( {
				link: 'https://example.test/journal/guide/guide/',
				linkIsFull: true,
				savedSlug: 'guide',
				editorTemplate: 'https://example.test/journal/%postname%/guide/',
				postName: 'updated',
			} )
		).toBe( 'https://example.test/journal/updated/guide/' );
	} );

	it( 'keeps a literal percent escape in a parent decoded once by core', () => {
		const parent = 'x%2520'.repeat( 3 );
		expect(
			blockServerPermalink( {
				editorTemplate: `https://example.test/${ 'x%20'.repeat( 3 ) }/%pagename%/`,
				encodedTemplate: `https://example.test/${ parent }/%pagename%/`,
				postName: 'child',
			} )
		).toBe( `https://example.test/${ parent }/child/` );
	} );

	it( 'builds a draft from the encoded template while it describes the same parents', () => {
		expect(
			blockServerPermalink( {
				link: 'https://example.test/?p=5',
				editorTemplate: editor,
				encodedTemplate: encoded,
				postName: '子',
			} )
		).toBe( 'https://example.test/%e8%a6%aa/%e5%ad%90/' );
	} );

	it( "builds a draft from the editor's template when the encoded one describes other parents", () => {
		expect(
			blockServerPermalink( {
				link: 'https://example.test/?p=5',
				editorTemplate: 'https://example.test/other/%pagename%/',
				encodedTemplate: encoded,
				postName: 'child',
			} )
		).toBe( 'https://example.test/other/child/' );
	} );

	it( 'keeps the saved link while only the parent is changed and not saved, as WordPress shows', () => {
		const link = 'https://example.test/old/child/';
		expect(
			blockServerPermalink( {
				link,
				linkIsFull: true,
				savedSlug: 'child',
				editorTemplate: 'https://example.test/old/%pagename%/',
				encodedTemplate: 'https://example.test/old/%pagename%/',
				postName: 'child',
			} )
		).toBe( link );
	} );

	it( 'keeps a saved encoded slug and a raw Unicode permalink base', () => {
		const base = 'https://example.test/旅旅旅旅旅旅旅旅旅旅/%postname%/';
		const url = blockServerPermalink( {
			editorTemplate: base,
			encodedTemplate: base,
			postName: 'example-unicode',
		} );

		expect( length( url ) ).toBe( 48 );
		expect( checkUrlLength( url ).status ).toBe( 'success' );
		expect(
			blockServerPermalink( {
				editorTemplate: editor,
				encodedTemplate: encoded,
				postName: '%e5%ad%90',
			} )
		).toBe( 'https://example.test/%e8%a6%aa/%e5%ad%90/' );
	} );
} );

describe( 'checkUrlLength', () => {
	it( 'passes at 90 characters and warns at 91, counting characters like mb_strlen()', () => {
		const base = 'https://example.test/';
		expect(
			checkUrlLength( base + 'a'.repeat( 90 - base.length ) ).status
		).toBe( 'success' );
		expect(
			checkUrlLength( base + 'a'.repeat( 91 - base.length ) ).status
		).toBe( 'warning' );
		expect(
			checkUrlLength( base + '😀'.repeat( 90 - base.length ) ).status
		).toBe( 'success' );
	} );
} );

describe( 'pageCheckUrl', () => {
	it( 'gives the page checks the URL the server counts, and falls back to the shown one', () => {
		expect(
			pageCheckUrl( {
				permalink: 'https://example.test/旅行/',
				serverPermalink: 'https://example.test/%e6%97%85%e8%a1%8c/',
			} )
		).toBe( 'https://example.test/%e6%97%85%e8%a1%8c/' );
		expect( pageCheckUrl( { permalink: 'https://example.test/a/' } ) ).toBe(
			'https://example.test/a/'
		);
		expect( pageCheckUrl( undefined ) ).toBe( '' );
	} );
} );
