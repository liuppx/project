import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import {test} from 'node:test';
import {checkDocumentation, headingSlug} from '../../scripts/check-docs.mjs';

function fixture(t, files) {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'project-docs-test-'));
    t.after(() => fs.rmSync(root, {recursive: true, force: true}));
    for (const [name, content] of Object.entries(files)) {
        const file = path.join(root, name);
        fs.mkdirSync(path.dirname(file), {recursive: true});
        fs.writeFileSync(file, content);
    }
    return root;
}

test('标题锚点保留中文并去除标点', () => {
    assert.equal(headingSlug('5. 权限、可见性与工作流'), '5-权限可见性与工作流');
    assert.equal(headingSlug('HTTP API / v1'), 'http-api--v1');
});

test('检查中文、重复标题、图片与 HTML 链接，并忽略代码块示例', t => {
    const root = fixture(t, {
        'README.md': '[文档](docs/README.md)\n',
        'docs/README.md': '[概念](architecture/核心概念.md#核心概念-1)\n[附录](architecture/核心概念.md#附录)\n![图](diagram.svg)\n<a href="architecture/核心概念.md">正文</a>\n\n```md\n[示例](missing.md)\n```\n',
        'docs/architecture/核心概念.md': '# 核心概念\n\n## 核心概念\n\n<span id="附录"></span>\n',
        'docs/diagram.svg': '<svg/>',
    });
    const report = checkDocumentation(root);
    assert.deepEqual(report.errors, []);
    assert.deepEqual(report.unlinked, []);
    assert.equal(report.localLinks, 5);
});

test('报告缺失目标、图片和标题锚点', t => {
    const root = fixture(t, {
        'docs/README.md': '[缺失](missing.md)\n![缺失图](missing.svg)\n[缺失标题](#unknown)\n',
    });
    const report = checkDocumentation(root);
    assert.equal(report.errors.length, 3);
    assert.equal(report.localLinks, 3);
});

test('相互链接的孤立文档仍必须从总入口可达', t => {
    const root = fixture(t, {
        'docs/README.md': '# 文档\n',
        'docs/a.md': '[B](b.md)\n',
        'docs/b.md': '[A](a.md)\n',
    });
    assert.deepEqual(checkDocumentation(root).unlinked, ['docs/a.md', 'docs/b.md']);
});

test('外部 URL 不参与本地可用性检查', t => {
    const root = fixture(t, {
        'docs/README.md': '[外部](https://example.com/unknown)\n[邮件](mailto:maintainer@example.com)\n',
    });
    const report = checkDocumentation(root);
    assert.equal(report.localLinks, 0);
    assert.deepEqual(report.errors, []);
});

test('目录链接可以导航到该目录的 README', t => {
    const root = fixture(t, {
        'docs/README.md': '[架构](architecture/#架构)\n',
        'docs/architecture/README.md': '# 架构\n',
    });
    const report = checkDocumentation(root);
    assert.deepEqual(report.errors, []);
    assert.deepEqual(report.unlinked, []);
});

test('报告无效的链接编码和缺失总入口', t => {
    const root = fixture(t, {
        'docs/topic.md': '[无效](#%zz)\n',
    });
    const report = checkDocumentation(root);
    assert.equal(report.errors.length, 2);
    assert.deepEqual(report.unlinked, ['docs/topic.md']);
});
