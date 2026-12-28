/*
 * Takes the comments out of scripts, files of their own and those within Blade views; called by package.php.
 * They are found with the parser that comes with Node, and what is left is parsed again and has to mean the same.
 */
'use strict';

const fs = require('fs');
const acorn = require('internal/deps/acorn/acorn/dist/acorn');
const KEPT = /^!|@license|@preserve|@copyright|^# source/i;
const MARK = '\x01';

// What Blade puts in later, as something of the same length a parser takes: a name for a value, blanks for a directive.
const named = (text) => '_'.repeat(text.length);
const blank = (text) => text.replace(/[^\n]/g, ' ');
const filled = (code) => code.replace(/\{\{.*?\}\}|\{!!.*?!!\}/gs, named)
    .replace(/@json(\((?:[^()]|\((?:[^()]|\([^()]*\))*\))*\))/g, named)
    .replace(/^[ \t]*@(?:php|if|elseif|foreach|unless|else|endif|endforeach|endunless|isset|endisset|can|endcan)\b.*$/gm, blank);

const parse = (code, onComment) => {
    const options = { ecmaVersion: 'latest', allowReturnOutsideFunction: true, onComment };
    try { return acorn.parse(code, { ...options, sourceType: 'script' }); } catch (error) { if (onComment) onComment.length = 0; return acorn.parse(code, { ...options, sourceType: 'module' }); }
};
const meaning = (code) => JSON.stringify(parse(filled(code)), (key, value) => (key === 'start' || key === 'end' ? undefined : typeof value === 'bigint' ? String(value) : value));

function clean(code) {
    const comments = [];
    parse(filled(code), comments);
    let out = '';
    let at = 0;
    for (const comment of comments) {
        if (KEPT.test(comment.value)) continue;
        out += code.slice(at, comment.start) + MARK;
        at = comment.end;
    }
    out += code.slice(at);
    out = out.replace(/(\n[ \t]*\n)(?:[ \t]*\x01(?:[ \t]*\x01)*[ \t]*\n)+[ \t]*\n/g, '$1')
        .replace(/^[ \t]*\x01(?:[ \t]*\x01)*[ \t]*\n/gm, '')
        .replace(/[ \t]*\x01(?=[ \t]*(?:\n|$))/g, '')
        .replace(/\x01[ \t]?/g, '');
    if (meaning(code) !== meaning(out)) throw new Error('would mean something else');
    return out;
}

let failed = false;
for (const file of process.argv.slice(2)) {
    const code = fs.readFileSync(file, 'utf8');
    try {
        const out = file.endsWith('.js') ? clean(code)
            : code.replace(/(<script\b[^>]*>)([\s\S]*?)(<\/script>)/g, (all, open, script, close) => (/type="(?!module|text\/javascript)/.test(open) || !script.trim() ? all : open + clean(script) + close));
        fs.writeFileSync(file, out);
    } catch (error) {
        console.error(`package: ${file}: ${error.message}`);
        failed = true;
    }
}
process.exit(failed ? 1 : 0);
