import assert from 'node:assert/strict';
import test from 'node:test';
import { mainPart, partTree, type Part } from '../../resources/js/lab/artifactParts.ts';

const part = (name: string, view: Part['view'] = 'text'): Part => ({ name, size: 10, view });

test('parts become a folder tree, folders before files, each level sorted', () => {
    const tree = partTree([part('xl/worksheets/sheet1.xml'), part('[Content_Types].xml'), part('xl/workbook.xml'), part('_rels/.rels')]);

    assert.deepEqual(
        tree.map((n) => n.label),
        ['_rels', 'xl', '[Content_Types].xml'],
    );
    const xl = tree.find((n) => n.label === 'xl')!;
    assert.deepEqual(
        xl.children!.map((n) => [n.label, n.type]),
        [
            ['worksheets', 'folder'],
            ['workbook.xml', 'file'],
        ],
    );
});

test('a file node is keyed by its exact part name, which is what the server looks up', () => {
    const tree = partTree([part('ppt/slides/slide1.xml')]);
    const slide = tree[0].children![0].children![0];

    assert.equal(slide.id, 'ppt/slides/slide1.xml');
    assert.equal(slide.ext, 'xml');
});

test('folder ids cannot collide with a part name', () => {
    const tree = partTree([part('word/document.xml')]);

    assert.equal(tree[0].id, 'dir:word');
});

test('it opens on the part that says what the document is', () => {
    assert.equal(mainPart([part('_rels/.rels'), part('ppt/presentation.xml')]), 'ppt/presentation.xml');
    assert.equal(mainPart([part('a.xml')]), 'a.xml');
    assert.equal(mainPart([]), null);
});
