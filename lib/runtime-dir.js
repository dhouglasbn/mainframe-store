const fs = require('node:fs/promises');
const path = require('node:path');

// Builds the writable copy of WordPress that PHP serves, at runtimeDir.
//
// serverlesswp's own version copies all of wp/ into /tmp on every cold start.
// This site's wp/ is about 590 MB, and Vercel's /tmp holds 500 MB, so that copy
// cannot fit. This version copies what WordPress may write to (uploads,
// mu-plugins and the small files) and wp-admin, and links the parts it only
// reads: wp-includes, plugins and themes. About 73 MB is copied instead of 590 MB.
//
// wp-admin must be a real copy. Its pages (async-upload.php, post.php and the
// rest) are opened by URL, and each finds WordPress from its own folder:
// require dirname(__DIR__) . '/wp-load.php'. PHP resolves __DIR__ through
// links, so with wp-admin linked, every admin page ran WordPress from the
// read-only bundle (/var/task/wp/) instead of runtimeDir. Media uploads from
// the admin then failed: "The uploaded file could not be moved to
// wp-content/uploads/2026/12." wp-includes is only ever loaded through ABSPATH,
// so it can stay linked.
//
// Plugins and themes are linked one folder at a time, the way WordPress
// expects a symlinked plugin: it maps each plugin folder's real path back to
// its URL. Single-file plugins are copied, because that mapping is per folder.
// A plugin file opened directly by URL that loads wp-load.php from its own
// folder would hit the same problem as wp-admin did; none here is known to.

// Read-only core folders in wp/, linked whole.
const LINKED_FOLDERS = new Set(['wp-includes']);
// Folders in wp-content whose sub-folders are linked one by one.
const LINKED_ENTRIES = new Set(['plugins', 'themes']);

async function setup(sourceDir, runtimeDir) {
    if (sourceDir === runtimeDir || runtimeDir.startsWith(sourceDir + path.sep)) {
        throw new Error('WordPress runtimeDir must be outside the site source directory.');
    }
    await fs.access(path.join(sourceDir, 'wp-config.php'));
    await fs.mkdir(path.dirname(runtimeDir), { recursive: true });
    const staging = await fs.mkdtemp(runtimeDir + '-');
    try {
        await buildRoot(sourceDir, staging);
        await fs.rename(staging, runtimeDir);
    } finally {
        // Only reached with files left if the build failed. fs.rm removes
        // links themselves, never what they point to.
        await fs.rm(staging, { recursive: true, force: true });
    }
}

async function buildRoot(sourceDir, targetDir) {
    for (const entry of await fs.readdir(sourceDir, { withFileTypes: true })) {
        const from = path.join(sourceDir, entry.name);
        const to = path.join(targetDir, entry.name);
        if (entry.isDirectory() && LINKED_FOLDERS.has(entry.name)) {
            await link(from, to);
        }
        else if (entry.isDirectory() && entry.name === 'wp-content') {
            await buildContent(from, to);
        }
        else {
            await copy(from, to);
        }
    }
}

async function buildContent(sourceDir, targetDir) {
    await fs.mkdir(targetDir);
    for (const entry of await fs.readdir(sourceDir, { withFileTypes: true })) {
        const from = path.join(sourceDir, entry.name);
        const to = path.join(targetDir, entry.name);
        if (entry.isDirectory() && LINKED_ENTRIES.has(entry.name)) {
            await fs.mkdir(to);
            for (const item of await fs.readdir(from, { withFileTypes: true })) {
                const itemFrom = path.join(from, item.name);
                const itemTo = path.join(to, item.name);
                await (item.isDirectory() ? link(itemFrom, itemTo) : copy(itemFrom, itemTo));
            }
        }
        else {
            await copy(from, to);
        }
    }
}

function link(from, to) {
    // 'junction' only matters on Windows, where it needs no admin rights; Linux ignores it.
    return fs.symlink(from, to, 'junction');
}

function copy(from, to) {
    return fs.cp(from, to, { recursive: true, dereference: true });
}

module.exports = { setup };
