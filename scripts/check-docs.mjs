#!/usr/bin/env node

import fs from 'node:fs';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import MarkdownIt from 'markdown-it';

const markdown = new MarkdownIt({html: true});

export function headingSlug(text) {
    return text.toLowerCase()
        .replace(/[^\p{L}\p{M}\p{N}\s_-]/gu, '')
        .replace(/\s/g, '-');
}

function collectMarkdown(directory) {
    return fs.readdirSync(directory, {withFileTypes: true}).flatMap(entry => {
        const target = path.join(directory, entry.name);
        return entry.isDirectory() ? collectMarkdown(target) : entry.name.endsWith('.md') ? [target] : [];
    }).sort();
}

export function checkDocumentation(root) {
    root = path.resolve(root);
    const docs = path.join(root, 'docs');
    const files = [
        ...collectMarkdown(docs),
        ...fs.readdirSync(root).filter(name => /^README(?:_[\w-]+)?\.md$/.test(name) || name === 'CLAUDE.md')
            .map(name => path.join(root, name)),
    ];
    const errors = [];
    const anchors = new Map();
    const graph = new Map();
    let localLinks = 0;

    function getAnchors(file) {
        if (anchors.has(file)) return anchors.get(file);
        const tokens = markdown.parse(fs.readFileSync(file, 'utf8'), {});
        const result = new Set();
        const occurrences = new Map();
        for (let index = 0; index < tokens.length; index++) {
            const token = tokens[index];
            if (token.type === 'heading_open') {
                const text = (tokens[index + 1].children || [])
                    .filter(child => !['html_inline', 'link_open', 'link_close'].includes(child.type))
                    .map(child => child.content).join('');
                const base = headingSlug(text);
                const seen = occurrences.get(base) || 0;
                result.add(base + (seen ? `-${seen}` : ''));
                occurrences.set(base, seen + 1);
            }
            const html = token.type.startsWith('html') ? [token] : (token.children || []).filter(child => child.type === 'html_inline');
            for (const fragment of html) {
                for (const match of fragment.content.matchAll(/\b(?:id|name)=["']([^"']+)["']/g)) result.add(match[1]);
            }
        }
        anchors.set(file, result);
        return result;
    }

    function verify(href, file) {
        if (!href || /^(?:[a-z][\w+.-]*:|\/\/)/i.test(href)) return;
        localLinks++;
        let target;
        let fragment;
        try {
            const hash = href.indexOf('#');
            const location = hash === -1 ? href : href.slice(0, hash);
            fragment = hash === -1 ? '' : decodeURIComponent(href.slice(hash + 1));
            const localPath = decodeURIComponent(location.split('?')[0]);
            target = localPath ? path.resolve(path.dirname(file), localPath) : file;
        } catch {
            errors.push(`${path.relative(root, file)} 的链接编码无效 ${href}`);
            return;
        }
        if (!fs.existsSync(target)) {
            errors.push(`${path.relative(root, file)} 的链接目标不存在 ${href}`);
            return;
        }
        if (fs.statSync(target).isDirectory() && fs.existsSync(path.join(target, 'README.md'))) {
            target = path.join(target, 'README.md');
        }
        graph.get(file).add(target);
        if (fragment && target.endsWith('.md') && !getAnchors(target).has(fragment)) {
            errors.push(`${path.relative(root, file)} 的标题锚点不存在 ${href}`);
        }
    }

    for (const file of files) {
        graph.set(file, new Set());
        for (const token of markdown.parse(fs.readFileSync(file, 'utf8'), {})) {
            for (const child of token.children || []) {
                if (child.type === 'link_open') verify(child.attrGet('href'), file);
                if (child.type === 'image') verify(child.attrGet('src'), file);
            }
            const html = token.type.startsWith('html') ? [token] : (token.children || []).filter(child => child.type === 'html_inline');
            for (const fragment of html) {
                for (const match of fragment.content.matchAll(/\b(?:src|href)=["']([^"']+)["']/g)) verify(match[1], file);
            }
        }
    }

    const entry = path.join(docs, 'README.md');
    const reachable = new Set();
    const pending = [entry];
    if (!fs.existsSync(entry)) errors.push('缺少文档入口 docs/README.md');
    while (pending.length) {
        const file = pending.pop();
        if (reachable.has(file)) continue;
        reachable.add(file);
        pending.push(...(graph.get(file) || []));
    }
    const unlinked = files.filter(file => file.startsWith(docs + path.sep) && !reachable.has(file))
        .map(file => path.relative(root, file));

    return {files: files.length, localLinks, errors, unlinked};
}

if (process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
    const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
    const report = checkDocumentation(root);
    console.log(`已检查 ${report.files} 个 Markdown 文件和 ${report.localLinks} 个本地链接。`);
    for (const error of report.errors) console.error(error);
    for (const file of report.unlinked) console.error(`文档入口无法导航到 ${file}`);
    if (report.errors.length || report.unlinked.length) {
        process.exitCode = 1;
    } else {
        console.log('本地链接、标题锚点、图片路径与文档入口导航检查通过。外部 URL 未进行网络可用性检查。');
    }
}
