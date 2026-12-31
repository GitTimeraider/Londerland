// Copies the frontend libraries Londerland loads from node_modules into assets/vendor
// and minifies Londerland's own stylesheets and scripts. Run with: npm ci && npm run build
import { cpSync, existsSync, mkdirSync, rmSync, writeFileSync, readFileSync, readdirSync } from 'node:fs';
import { createHash } from 'node:crypto';
import { dirname, join, relative, resolve, sep } from 'node:path';
import { fileURLToPath } from 'node:url';
import * as esbuild from 'esbuild';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const modules = join(root, 'node_modules');
const vendor = join(root, 'assets', 'vendor');

// [package path inside node_modules, destination inside assets/vendor]
const assets = [
	['bootstrap/dist/css/bootstrap.min.css', 'bootstrap/bootstrap.min.css'],
	['bootstrap/dist/js/bootstrap.bundle.min.js', 'bootstrap/bootstrap.bundle.min.js'],
	['jquery/dist/jquery.min.js', 'jquery/jquery.min.js'],
	['@fortawesome/fontawesome-free/css/all.min.css', 'fontawesome/css/all.min.css'],
	['@fortawesome/fontawesome-free/css/v4-shims.min.css', 'fontawesome/css/v4-shims.min.css'],
	['@fortawesome/fontawesome-free/webfonts', 'fontawesome/webfonts'],
	['@mdi/font/css/materialdesignicons.min.css', 'mdi/css/materialdesignicons.min.css'],
	['@mdi/font/fonts', 'mdi/fonts'],
	['simple-line-icons/css/simple-line-icons.css', 'simple-line-icons/css/simple-line-icons.css'],
	['simple-line-icons/fonts', 'simple-line-icons/fonts'],
	['metismenu/dist/metisMenu.min.js', 'metismenu/metisMenu.min.js'],
	['metismenu/dist/metisMenu.min.css', 'metismenu/metisMenu.min.css'],
	// moment without its 130 locales; index.php adds the one locale the browser asks for (momentLocaleScript())
	['moment/min/moment.min.js', 'moment/moment.min.js'],
	['moment/locale', 'moment/locale'],
	// time zone data for this year +/- 5 (the full history is four times bigger and only older dates need it)
	['moment-timezone/builds/moment-timezone-with-data-10-year-range.min.js', 'moment/moment-timezone-with-data-10-year-range.min.js'],
	// es5.js is the minified build without the polyfills that bundled.js carries for old browsers
	['bowser/es5.js', 'bowser/bowser.min.js'],
	['arrive/minified/arrive.min.js', 'arrive/arrive.min.js'],
	['vanilla-lazyload/dist/lazyload.min.js', 'vanilla-lazyload/lazyload.min.js'],
	['ace-builds/src-min-noconflict', 'ace'],
	['datatables.net/js/dataTables.min.js', 'datatables/dataTables.min.js'],
	['datatables.net-bs5/js/dataTables.bootstrap5.min.js', 'datatables/dataTables.bootstrap5.min.js'],
	['datatables.net-bs5/css/dataTables.bootstrap5.min.css', 'datatables/dataTables.bootstrap5.min.css'],
	['magnific-popup/dist/jquery.magnific-popup.min.js', 'magnific-popup/jquery.magnific-popup.min.js'],
	['magnific-popup/dist/magnific-popup.css', 'magnific-popup/magnific-popup.css'],
	['sweetalert2/dist/sweetalert2.all.min.js', 'sweetalert2/sweetalert2.all.min.js'],
	['alertifyjs/build/alertify.min.js', 'alertifyjs/alertify.min.js'],
	['alertifyjs/build/css', 'alertifyjs/css'],
	['@simonwep/pickr/dist/pickr.min.js', 'pickr/pickr.min.js'],
	['@simonwep/pickr/dist/themes/nano.min.css', 'pickr/nano.min.css'],
	['dropzone/dist/dropzone-min.js', 'dropzone/dropzone-min.js'],
	['dropzone/dist/dropzone.css', 'dropzone/dropzone.css'],
	['tom-select/dist/js/tom-select.complete.min.js', 'tom-select/tom-select.complete.min.js'],
	['tom-select/dist/css/tom-select.bootstrap5.min.css', 'tom-select/tom-select.bootstrap5.min.css'],
	['tinymce', 'tinymce'],
	['tinykeys/dist/tinykeys.umd.js', 'tinykeys/tinykeys.umd.js'],
	['tabulator-tables/dist/js/tabulator.min.js', 'tabulator/tabulator.min.js'],
	['tabulator-tables/dist/css/tabulator_bootstrap5.min.css', 'tabulator/tabulator_bootstrap5.min.css'],
	['sortablejs/Sortable.min.js', 'sortablejs/Sortable.min.js'],
	['overlayscrollbars/browser/overlayscrollbars.browser.es6.min.js', 'overlayscrollbars/overlayscrollbars.browser.es6.min.js'],
	['overlayscrollbars/styles/overlayscrollbars.min.css', 'overlayscrollbars/overlayscrollbars.min.css'],
	['rapidoc/dist/rapidoc-min.js', 'rapidoc/rapidoc-min.js'],
	['swagger-ui-dist/swagger-ui-bundle.js', 'swagger-ui/swagger-ui-bundle.js'],
	['swagger-ui-dist/swagger-ui-standalone-preset.js', 'swagger-ui/swagger-ui-standalone-preset.js'],
	['swagger-ui-dist/swagger-ui.css', 'swagger-ui/swagger-ui.css'],
	['@highlightjs/cdn-assets/highlight.min.js', 'highlightjs/highlight.min.js'],
	['@highlightjs/cdn-assets/styles/github-dark.min.css', 'highlightjs/github-dark.min.css'],
	['marked/lib/marked.umd.js', 'marked/marked.umd.js'],
	['dompurify/dist/purify.min.js', 'dompurify/purify.min.js'],
	['@highlightjs/cdn-assets/styles/default.min.css', 'highlightjs/default.min.css'],
];

// Londerland's own files: [source, minified output]
const ownFiles = [
	['css/dark.css', 'css/dark.min.css'],
	['css/light.css', 'css/light.min.css'],
	['css/londerland.css', 'css/londerland.min.css'],
	['js/custom.js', 'js/custom.min.js'],
	['js/functions.js', 'js/functions.min.js'],
	['js/helpers.js', 'js/helpers.min.js'],
	['js/i18n.js', 'js/i18n.min.js'],
	// not part of the start-up file: fetched the first time the command palette opens
	['js/palette.js', 'js/palette.min.js'],
	// not part of the start-up file either: fetched the first time an easter egg is found
	['js/eastereggs.js', 'js/eastereggs.min.js'],
	// settings pages, fetched when they are opened: the page editor and the visitor statistics
	['js/pages.js', 'js/pages.min.js'],
	['js/visitors.js', 'js/visitors.min.js'],
];


rmSync(vendor, { recursive: true, force: true });
for (const [from, to] of assets) {
	const source = join(modules, from);
	if (!existsSync(source)) {
		throw new Error(`Missing ${from} - is the package installed (npm ci)?`);
	}
	mkdirSync(dirname(join(vendor, to)), { recursive: true });
	cpSync(source, join(vendor, to), { recursive: true });
}

// A stylesheet with its @import-ed stylesheets written into it, so the browser does not have to fetch them one after the
// other before it can draw the page. url()s in an imported file are rewritten to be relative to the importing file.
function inlineImports(file) {
	const css = readFileSync(file, 'utf8');
	return css.replace(/@import\s+(?:url\(\s*)?["']?([^"')\s]+)["']?\s*\)?\s*;/g, (statement, path) => {
		if (/^[a-z]+:|^\/\//i.test(path)) {
			return statement;
		}
		const imported = resolve(dirname(file), path);
		return inlineImports(imported).replace(/url\(\s*["']?([^"')]+)["']?\s*\)/g, (match, url) => {
			if (/^([a-z]+:|\/|#)/i.test(url)) {
				return match;
			}
			return `url(${relative(dirname(file), resolve(dirname(imported), url)).split(sep).join('/')})`;
		});
	});
}

for (const [from, to] of ownFiles) {
	const loader = from.endsWith('.css') ? 'css' : 'js';
	const source = loader === 'css' ? inlineImports(join(root, from)) : readFileSync(join(root, from), 'utf8');
	const result = await esbuild.transform(source, { loader, minify: true, legalComments: 'none' });
	writeFileSync(join(root, to), result.code);
}

// The scripts index.php loads for start-up, in the order they have to run, as one file (js/londerland.min.js): one
// request instead of twelve. None of them starts with "use strict" or reads document.currentScript, so joining them
// changes nothing; each is ended with a semicolon so the next cannot continue its last statement.
const startupScripts = [
	'assets/vendor/jquery/jquery.min.js',
	'assets/vendor/bootstrap/bootstrap.bundle.min.js',
	'assets/vendor/metismenu/metisMenu.min.js',
	'assets/vendor/bowser/bowser.min.js',
	'assets/vendor/arrive/arrive.min.js',
	'assets/vendor/vanilla-lazyload/lazyload.min.js',
	'assets/vendor/magnific-popup/jquery.magnific-popup.min.js',
	'assets/vendor/tinykeys/tinykeys.umd.js',
	'js/i18n.min.js',
	'js/helpers.min.js',
	'js/functions.min.js',
	'js/custom.min.js',
];
writeFileSync(join(root, 'js/londerland.min.js'), startupScripts.map((file) => {
	const code = readFileSync(join(root, file), 'utf8').replace(/\/\/# sourceMappingURL=\S+\s*$/, '').trimEnd();
	if (/^(\s|\/\*[\s\S]*?\*\/|\/\/[^\n]*\n)*["']use strict["']/.test(code)) {
		throw new Error(`${file} starts with "use strict", which would apply to the scripts after it in js/londerland.min.js`);
	}
	return `/* ${file} */\n${code}\n;`;
}).join('\n'));

// Fonts are linked from stylesheets, so they cannot carry the ?v=<commit> that index.php puts on the stylesheets. They get
// ?v=<hash of the font file> instead: Apache lets browsers keep files with ?v= for a year, and the address changes when the
// font does. assets/vendor/asset-versions.json lists the same hashes for the fonts index.php preloads (Londerland::assetUrl()).
const fontFile = /\.(woff2?|ttf|otf|eot|svg)$/i;
const fileVersions = new Map();
function fileVersion(file) {
	if (!fileVersions.has(file)) {
		fileVersions.set(file, createHash('sha256').update(readFileSync(file)).digest('hex').slice(0, 12));
	}
	return fileVersions.get(file);
}
function versionFontUrls(file) {
	const css = readFileSync(file, 'utf8');
	const versioned = css.replace(/url\(\s*(["']?)([^"')]+)\1\s*\)/g, (match, quote, url) => {
		const [, path, query = '', hash = ''] = url.match(/^([^?#]*)(\?[^#]*)?(#.*)?$/);
		const target = resolve(dirname(file), path);
		if (/^([a-z]+:|\/)/i.test(path) || !fontFile.test(path) || !existsSync(target)) {
			return match;
		}
		const version = `v=${fileVersion(target)}`;
		return `url(${quote}${path}${query ? `${query}&${version}` : `?${version}`}${hash}${quote})`;
	});
	if (versioned !== css) {
		writeFileSync(file, versioned);
	}
}
function cssFiles(directory) {
	return readdirSync(directory, { withFileTypes: true }).flatMap((entry) => {
		const path = join(directory, entry.name);
		return entry.isDirectory() ? cssFiles(path) : (entry.name.endsWith('.css') ? [path] : []);
	});
}
for (const file of [...cssFiles(vendor), ...ownFiles.filter(([from]) => from.endsWith('.css')).map(([, to]) => join(root, to))]) {
	versionFontUrls(file);
}
writeFileSync(join(vendor, 'asset-versions.json'), JSON.stringify(Object.fromEntries(
	[...fileVersions].map(([file, version]) => [relative(root, file).split(sep).join('/'), version]).sort()
), null, '\t'));

// Material Design Icons renamed many icons over the years; keep the old names (stored in users' tab and
// bookmark settings) working by mapping every alias to its current glyph
const mdiMeta = JSON.parse(readFileSync(join(modules, '@mdi/svg/meta.json'), 'utf8'));
const mdiNames = new Set(mdiMeta.map((icon) => icon.name));
const mdiAliases = new Map();
for (const icon of mdiMeta) {
	for (const alias of icon.aliases) {
		// an alias can be listed on several icons; the first (oldest) one is what it used to mean
		if (!mdiNames.has(alias) && !mdiAliases.has(alias)) {
			mdiAliases.set(alias, `.mdi-${alias}::before{content:"\\${icon.codepoint}"}`);
		}
	}
}
writeFileSync(join(vendor, 'mdi/css/materialdesignicons-aliases.min.css'), [...mdiAliases.values()].join(''));

// Icon picker list (api/v2/icon): the fixed sets in js/icons.json plus every icon of the bundled Font Awesome and MDI fonts
const pickerSets = JSON.parse(readFileSync(join(root, 'js/icons.json'), 'utf8'));
const faMeta = JSON.parse(readFileSync(join(modules, '@fortawesome/fontawesome-free/metadata/icon-families.json'), 'utf8'));
const faIcons = Object.entries(faMeta).flatMap(([name, icon]) => {
	const styles = (icon.familyStylesByLicense?.free ?? []).map((free) => free.style);
	if (styles.includes('solid')) {
		return [{ id: `fontawesome::${name}`, text: name }];
	}
	return styles.includes('brands') ? [{ id: `fontawesome-brands::${name}`, text: name }] : [];
});
const iconSets = pickerSets.map((set) => {
	if (set.text === 'Font Awesome') {
		return { text: set.text, children: faIcons };
	}
	if (set.text === 'Materialize') {
		return { text: set.text, children: mdiMeta.filter((icon) => !icon.deprecated).map((icon) => ({ id: `materialize::${icon.name}`, text: icon.name })) };
	}
	return set;
});
writeFileSync(join(vendor, 'icons.json'), JSON.stringify(iconSets));

console.log(`Copied ${assets.length} vendor assets, minified ${ownFiles.length} Londerland files, bundled ${startupScripts.length} start-up scripts, versioned ${fileVersions.size} fonts, ${mdiAliases.size} icon aliases`);
