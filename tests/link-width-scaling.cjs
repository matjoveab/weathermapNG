const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

function loadWidthFunction(file) {
    const source = fs.readFileSync(path.join(__dirname, file), 'utf8');
    const start = source.indexOf('function getBandwidthBasedLinkWidth(');
    assert.notEqual(start, -1, `${file} defines capacity-based width`);
    const end = source.indexOf('\n}', start);
    assert.notEqual(end, -1, `${file} width function is complete`);
    const context = {};
    vm.createContext(context);
    vm.runInContext(source.slice(start, end + 2), context);
    return context.getBandwidthBasedLinkWidth;
}

for (const file of ['../resources/js/editor-canvas.js', '../resources/js/embed-app.js']) {
    const widthFor = loadWidthFunction(file);
    const tenGbps = widthFor(10000000000, 2);
    const thirtyGbps = widthFor(30000000000, 2);
    const fortyGbps = widthFor(40000000000, 2);
    const hundredGbps = widthFor(100000000000, 2);

    assert.equal(tenGbps, 2, `${file}: 10 Gbps uses the configured base width`);
    assert.ok(thirtyGbps >= tenGbps * 1.5, `${file}: 30 Gbps is visibly thicker than 10 Gbps`);
    assert.ok(fortyGbps > tenGbps, `${file}: 40 Gbps LAG is thicker than 10 Gbps`);
    assert.ok(hundredGbps > fortyGbps, `${file}: 100 Gbps is thicker than a 40 Gbps LAG`);
    assert.ok(hundredGbps >= fortyGbps * 1.25, `${file}: 100 Gbps is noticeably thicker than 40 Gbps`);
    assert.equal(widthFor(null, 2), 2, `${file}: unknown capacity keeps the base width`);
    assert.equal(widthFor(1000000000000, 20), 20, `${file}: width is capped`);
}

console.log('PASS: editor and viewer scale link width with capacity');
