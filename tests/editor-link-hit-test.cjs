const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../resources/js/editor-canvas.js'), 'utf8');

function functionBody(name) {
    const start = source.indexOf('function ' + name + '(');
    assert.notEqual(start, -1, `${name} exists`);
    const next = source.indexOf('\nfunction ', start + 1);
    return next === -1 ? source.slice(start) : source.slice(start, next);
}

const segmentContext = {};
vm.createContext(segmentContext);
vm.runInContext(functionBody('buildLinkHitSegments'), segmentContext);

const straight = segmentContext.buildLinkHitSegments([{ x: 0, y: 0 }, { x: 100, y: 0 }], 'straight');
assert.equal(straight.length, 1);
assert.deepEqual({ ...straight[0] }, { x1: 0, y1: 0, x2: 100, y2: 0 });

const curved = segmentContext.buildLinkHitSegments([
    { x: 0, y: 0 },
    { x: 50, y: 50 },
    { x: 100, y: 0 },
], 'curved');
assert.equal(curved.length, 32, 'curves are sampled for accurate hit testing');

const link = { _segs: straight };
const context = {
    S: {
        canvas: { getBoundingClientRect: () => ({ width: 800 }) },
        mapWidth: 800,
        viewScale: 1,
        links: [link],
        linkMode: false,
    },
    getCanvasPoint: () => ({ x: 50, y: 6 }),
    getNodeAt: () => null,
    openLinkModal(index) { context.openedLinkIndex = index; },
};
vm.createContext(context);
vm.runInContext(functionBody('getLinkAt') + functionBody('handleMouseDown'), context);

assert.equal(context.getLinkAt(50, 6), link, 'click tolerance includes nearby points');
assert.equal(context.getLinkAt(50, 9), null, 'click tolerance excludes distant points');
context.handleMouseDown({ button: 0 });
assert.equal(context.openedLinkIndex, 0, 'clicking a link opens its Configure Link modal');

context.S.viewScale = 2;
assert.equal(context.getLinkAt(50, 6), null, 'hit tolerance follows zoom level');
assert.equal(context.getLinkAt(50, 3.9), link, 'zoomed link remains clickable');

const curveMidpoint = curved[7];
const curveLink = { _segs: curved };
context.S.links = [curveLink];
assert.equal(context.getLinkAt((curveMidpoint.x1 + curveMidpoint.x2) / 2, (curveMidpoint.y1 + curveMidpoint.y2) / 2), curveLink,
    'curved link hit test follows the rendered curve');

console.log('PASS: clicking straight and curved links opens their configuration modal');
