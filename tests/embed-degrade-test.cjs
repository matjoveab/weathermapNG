const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { particleBudget } = require('../resources/js/svg-export.js');

const root = path.join(__dirname, '..');
const app = fs.readFileSync(path.join(root, 'resources/js/embed-app.js'), 'utf8');
const view = fs.readFileSync(path.join(root, 'resources/views/embed.blade.php'), 'utf8');
const docs = fs.readFileSync(path.join(root, 'docs/EMBED.md'), 'utf8');

// Mirror tests/OverlayAlignmentTest.php's function extraction.
function functionBody(source, name) {
    const start = source.indexOf('function ' + name + '(');
    assert.notEqual(start, -1, `${name} exists`);
    const next = source.indexOf('\n    function ', start + 1);
    return next === -1 ? source.slice(start) : source.slice(start, next);
}

const count = (haystack, needle) => haystack.split(needle).length - 1;

// Real zero traffic remains distinct from missing data in the map tooltip.
const context = { currentMetric: 'percent', scale: 'bits' };
vm.createContext(context);
vm.runInContext(functionBody(app, 'getLinkMetric') + functionBody(app, 'getLinkPct') + functionBody(app, 'humanBits'), context);
const emptyLink = { live: { in_bps: null, out_bps: null, pct: null, bandwidth: 1e9 } };
assert.equal(context.getLinkMetric(emptyLink), null);
assert.equal(context.getLinkPct(emptyLink, null), null);
assert.equal(context.humanBits(null), 'N/A');
const idleLink = { live: { in_bps: 0, out_bps: 0, pct: 0, bandwidth: 1e9 } };
assert.equal(context.getLinkMetric(idleLink), 0);
assert.equal(context.getLinkPct(idleLink, 0), 0);
assert.equal(context.humanBits(0), '0 b/s');
const activeLink = { live: { in_bps: 5e8, out_bps: 2e8, pct: null, bandwidth: 1e9 } };
assert.equal(context.getLinkPct(activeLink, context.getLinkMetric(activeLink)), 50);

// Kiosk fits the whole map into the viewport, capped at twice its native size.
const fitContext = {
    mapData: { width: 800, height: 600, nodes: [], links: [] },
    canvas: { width: 1920, height: 1080 },
    ctx: { clearRect() {}, fillRect() {}, save() {}, restore() {}, translate() {}, scale() {} },
    bgImg: null,
    nodeGeoms: [], linkGeoms: [],
    WMNG_CONFIG: { kioskEnabled: true },
    userScale: 1, userOffsetX: 0, userOffsetY: 0,
    worldViewRect: () => ({}), renderOverlay() {}, updateStatus() {}, drawMinimap() {},
};
vm.createContext(fitContext);
vm.runInContext(functionBody(app, 'renderMap'), fitContext);
fitContext.renderMap();
assert.equal(fitContext.viewScale, 1.8);
assert.equal(fitContext.viewOffsetX, 240);
assert.equal(fitContext.viewOffsetY, 0);
fitContext.canvas = { width: 3840, height: 2160 };
fitContext.renderMap();
assert.equal(fitContext.viewScale, 2, 'upscaling is capped');
assert.equal(fitContext.viewOffsetX, 1120);
assert.equal(fitContext.viewOffsetY, 480);
fitContext.canvas = { width: 400, height: 300 };
fitContext.renderMap();
assert.equal(fitContext.viewScale, 0.5, 'large maps still fit smaller screens');
fitContext.canvas = { width: 1920, height: 1080 };
fitContext.WMNG_CONFIG.kioskEnabled = false;
fitContext.renderMap();
assert.equal(fitContext.viewScale, 1, 'normal view does not upscale');
fitContext.WMNG_CONFIG.kioskEnabled = true;
fitContext.userScale = 1.2;
fitContext.userOffsetX = 25;
fitContext.renderMap();
assert.equal(fitContext.viewScale, 1.8 * 1.2, 'manual zoom remains effective');
assert.equal(fitContext.viewOffsetX, 265, 'manual pan remains effective');

// Traffic details and the graph occupy one popup, which follows the pointer
// and stays within the viewport when the pointer is near an edge.
assert.match(view, /id="tooltip"[^>]*>[\s\S]*?id="tooltip-content"[\s\S]*?id="graph-popup"/);
const hoverContext = {
    hoverPosition: { x: 790, y: 590 },
    tooltip: { style: { display: 'block' }, offsetWidth: 300, offsetHeight: 180 },
    window: { innerWidth: 800, innerHeight: 600 },
    document: { getElementById: () => ({ getBoundingClientRect: () => ({ left: 20, top: 30 }) }) },
};
vm.createContext(hoverContext);
vm.runInContext(functionBody(app, 'positionTooltip'), hoverContext);
hoverContext.positionTooltip();
assert.equal(hoverContext.tooltip.style.left, '460px');
assert.equal(hoverContext.tooltip.style.top, '370px');
hoverContext.hoverPosition = { x: 100, y: 100 };
hoverContext.positionTooltip();
assert.equal(hoverContext.tooltip.style.left, '90px');
assert.equal(hoverContext.tooltip.style.top, '80px');

const hoverImages = [];
const graphContext = {
    graphsEnabled: true,
    graphBaseUrl: '/graph',
    graphHoverTarget: null,
    graphHoverImg: null,
    graphPopup: { style: {}, innerHTML: '', children: [], appendChild(el) { this.children.push(el); } },
    tooltip: { style: {} },
    document: { createElement: () => ({}) },
    Image: class { constructor() { hoverImages.push(this); } },
    positionTooltip() { graphContext.positionCalls++; },
    positionCalls: 0,
    hideGraphPopup() { graphContext.hidden = true; },
};
vm.createContext(graphContext);
const graphStart = app.indexOf('    function showGraphPopup(');
const graphEnd = app.indexOf("    document.getElementById('map-canvas').addEventListener('mousemove'", graphStart);
assert.ok(graphStart >= 0 && graphEnd > graphStart);
vm.runInContext(app.slice(graphStart, graphEnd), graphContext);
const firstTarget = { type: 'link', data: { port_id_a: 1, source_port_name: 'Port & 1' } };
graphContext.graphHoverTarget = firstTarget;
graphContext.showGraphPopup(firstTarget);
const secondTarget = { type: 'link', data: { port_id_b: 2, destination_port_name: 'Port & 2' } };
graphContext.graphHoverTarget = secondTarget;
graphContext.showGraphPopup(secondTarget);
hoverImages[0].onerror();
assert.equal(graphContext.hidden, undefined, 'an old image failure must not hide a new graph');
hoverImages[1].onload();
assert.equal(graphContext.graphPopup.children[1].textContent, 'Port: Port & 2');
assert.equal(graphContext.positionCalls, 1, 'position once the image size is known');

const listeners = {};
const timers = new Map();
const images = [];
const warnings = [];
let nextTimer = 0;
const elements = {
    'tooltip': { style: { display: 'none' }, offsetWidth: 300, offsetHeight: 180 },
    'tooltip-content': { innerHTML: '' },
    'graph-popup': { style: { display: 'none' }, innerHTML: '', appendChild() {} },
    'map-container': { getBoundingClientRect: () => ({ left: 0, top: 0 }) },
    'map-canvas': { addEventListener(type, handler) { listeners[type] = handler; } },
};
const interaction = {
    document: { getElementById: id => elements[id], createElement: () => ({}) },
    window: { innerWidth: 800, innerHeight: 600 },
    canvas: { getBoundingClientRect: () => ({ left: 0, top: 0 }) },
    nodeGeoms: [],
    linkGeoms: [{ x1: 0, y1: 10, x2: 100, y2: 10, pct: 10, inBps: 1, outBps: 2, link: { id: 1, port_id_a: 1 } }],
    viewOffsetX: 0, viewOffsetY: 0, viewScale: 1,
    graphsEnabled: true, nodeMetricsEnabled: true, graphBaseUrl: '/graph',
    humanBits: value => String(value),
    escapeHtml: value => String(value),
    distToSegment: (x, y, x1, y1) => Math.abs(y - y1),
    Image: class { constructor() { images.push(this); } },
    setTimeout(fn) { const id = ++nextTimer; timers.set(id, fn); return id; },
    clearTimeout(id) { timers.delete(id); },
    console: { warn: (...args) => warnings.push(args) },
};
vm.createContext(interaction);
const interactionStart = app.indexOf('    let graphHoverTimer = null;');
const interactionEnd = app.indexOf('    // Click: node', interactionStart);
assert.ok(interactionStart >= 0 && interactionEnd > interactionStart);
vm.runInContext(app.slice(interactionStart, interactionEnd), interaction);
const move = (x, y) => listeners.mousemove({ clientX: x, clientY: y });
const runTimer = () => {
    const [id, fn] = timers.entries().next().value;
    timers.delete(id);
    fn();
};
move(20, 10);
assert.equal(elements.tooltip.style.display, 'none', 'do not show details before the graph');
move(25, 10);
assert.equal(timers.size, 1, 'moving over the same link does not restart the delay');
runTimer();
assert.equal(elements.tooltip.style.display, 'none', 'do not show a loading popup');
images[0].onload();
assert.equal(elements.tooltip.style.display, 'block');
assert.equal(elements['graph-popup'].style.display, 'block');

interaction.linkGeoms[0].link = { id: 2, port_id_a: 2 };
move(25, 10);
assert.equal(elements.tooltip.style.display, 'none', 'hide the previous target while the next graph loads');
runTimer();
images[1].onerror();
assert.equal(elements.tooltip.style.display, 'block', 'show details when a graph fails');
assert.equal(elements['graph-popup'].style.display, 'none');
assert.equal(warnings.length, 1);
listeners.mouseleave();
assert.equal(elements.tooltip.style.display, 'none');

move(25, 10);
runTimer();
listeners.mouseleave();
images[2].onload();
assert.equal(elements.tooltip.style.display, 'none', 'a graph finishing after mouseleave must not show a popup');

interaction.graphsEnabled = false;
move(25, 10);
assert.equal(elements.tooltip.style.display, 'block', 'show details immediately with graphs disabled');
assert.equal(timers.size, 0);
interaction.graphsEnabled = true;
interaction.linkGeoms[0].link = { id: 3 };
move(25, 10);
assert.equal(elements.tooltip.style.display, 'block', 'show details immediately when there is no graph target');

interaction.linkGeoms[0].link = { id: 4, port_id_a: 4 };
move(25, 10);
runTimer();
const hoveredNode = { id: 8, device_id: 8, label: 'Router', metrics: { cpu: 0, mem: 45.6 }, traffic: { in_bps: 10, out_bps: 20, sum_bps: 30 } };
interaction.nodeGeoms.push({ x: 50, y: 50, r: 10, node: hoveredNode });
move(50, 50);
assert.equal(elements.tooltip.style.display, 'block', 'node tooltip shows immediately');
assert.equal(elements['graph-popup'].style.display, 'none', 'node tooltip has no device graph');
assert.match(elements['tooltip-content'].innerHTML, /CPU: 0%/);
assert.match(elements['tooltip-content'].innerHTML, /MEM: 46%/);
assert.match(elements['tooltip-content'].innerHTML, /Total \(In \+ Out\): 30/);
assert.equal(timers.size, 0, 'node hover does not schedule a graph');
images[3].onload();
assert.equal(elements['graph-popup'].style.display, 'none', 'a previous link graph must not appear on the node');
hoveredNode.metrics = { cpu: null, mem: 101 };
move(50, 50);
assert.doesNotMatch(elements['tooltip-content'].innerHTML, /CPU:/);
assert.match(elements['tooltip-content'].innerHTML, /MEM: 100%/);
interaction.nodeMetricsEnabled = false;
move(50, 50);
assert.doesNotMatch(elements['tooltip-content'].innerHTML, /CPU:|MEM:/);
assert.match(elements['tooltip-content'].innerHTML, /Router/);

// --- LAN-273: particle budget math ---

const tiers = [
    [0, 1], [100, 1], [150, 1],
    [151, 0.5], [300, 0.5],
    [301, 0.25], [1500, 0.25], [5000, 0.25],
];
for (const [links, multiplier] of tiers) {
    const budget = particleBudget(links);
    assert.equal(budget.multiplier, multiplier);
    assert.ok(budget.linkCount * budget.perLinkCap <= budget.cap, `<=1500 particles at ${links} links`);
}
assert.equal(particleBudget(1500).perLinkCap, 1, '1500 links ⇒ one particle per link');
assert.equal(particleBudget(1501).perLinkCap, 0, 'over-cap maps drop particles instead of exceeding the cap');

// Existing particles change speed with live utilization rather than retaining
// a random speed chosen once when first created.
const flowParticles = {};
const flowContext = {
    particles: flowParticles,
    particleDensity: 1,
    particleSpeed: 1,
    debugDots: false,
    pathLength: () => 100,
    particleBudgetForMap: () => ({ multiplier: 1, perLinkCap: 1500 }),
    getPointOnPath: (points, progress) => ({ x: progress * 100, y: 0 }),
    Math: Object.assign(Object.create(Math), { random: () => 0.5 }),
};
vm.createContext(flowContext);
vm.runInContext(functionBody(app, 'drawFlowParticles'), flowContext);
const noOpCanvas = new Proxy({}, { get: () => () => {} });
const flowLink = { id: 'flow', live: { in_bps: 0, out_bps: 100 } };
flowContext.drawFlowParticles(flowLink, 0, 0, 100, 0, 20, null, noOpCanvas);
const particle = flowParticles.flow.forward[0];
const slowProgress = particle.progress;
assert.equal(particle.speed, undefined, 'particle speed is no longer randomized and cached');
flowContext.drawFlowParticles(flowLink, 0, 0, 100, 0, 80, null, noOpCanvas);
const fastProgress = particle.progress;
const normalUtilizationStep = fastProgress - slowProgress;
assert.ok(normalUtilizationStep > 0.003, 'higher utilization moves existing particles faster');
flowContext.drawFlowParticles(flowLink, 0, 0, 100, 0, 1, null, noOpCanvas);
const lowProgress = particle.progress;
const lowUtilizationStep = lowProgress - fastProgress;
assert.ok(lowUtilizationStep > 0, 'low but nonzero utilization still moves particles');
assert.ok(lowUtilizationStep < normalUtilizationStep, 'low utilization moves particles slower than normal utilization');
flowContext.drawFlowParticles(flowLink, 0, 0, 100, 0, 0, null, noOpCanvas);
assert.ok(particle.progress - lowProgress < lowProgress - fastProgress, 'zero utilization with traffic has no animation speed');

// embed-app applies the budget when building particles and keeps the controls.
const budgetHelper = functionBody(app, 'particleBudgetForMap');
assert.ok(budgetHelper.includes('svgExport.particleBudget('), 'map budget comes from the shared helper');
const particles = functionBody(app, 'drawFlowParticles');
assert.ok(particles.includes('particleBudgetForMap()'), 'particle count consults the map-wide budget');
assert.ok(particles.includes('Math.min(budget.perLinkCap'), 'per-link allowance is capped');
assert.ok(particles.includes('budget.multiplier'), 'link-count density multiplier applied');
assert.ok(particles.includes('particleDensity'), 'user density slider still scales the count');
assert.ok(particles.includes('particleSpeed'), 'user speed slider untouched');
assert.ok(particles.includes('particleCount <= 0'), 'a zero allowance skips the link');
assert.ok(!particles.includes('speed: speedFactor'), 'particle speed does not use random variation');
assert.equal(count(particles, '.save()'), count(particles, '.restore()'), 'canvas state stays balanced');

// Node names remain visible without drawing the traffic total.
const node = functionBody(app, 'drawNode');
assert.ok(node.includes('ctx.fillText(node.label || node.id, x, labelY)'), 'primary node labels remain visible');
assert.ok(!node.includes('node.metrics.cpu'), 'CPU/MEM text is not drawn on the map');
assert.ok(node.includes('metaStyle.shape || getNodeType(node)'), 'meta.shape overrides the device shape');
assert.ok(node.includes('metaStyle.label_color'), 'meta.label_color overrides the label color');
assert.ok(node.includes('svgExport.sizeScale(metaStyle.size)'), 'meta.size scales the node');
assert.ok(app.includes('if (node?.meta?.color) return node.meta.color;'), 'meta.color still wins the fill');
vm.runInContext(functionBody(app, 'getNodeType'), context);
assert.equal(context.getNodeType({ label: 'device-01', device_id: 42 }), 'network');
assert.equal(context.getNodeType({ label: 'device-01' }), 'default');
assert.equal(context.getNodeType({ label: 'core-router', device_id: 42 }), 'network');
assert.equal(context.getNodeType({ label: 'core-switch', device_id: 42 }), 'network');
assert.equal(context.getNodeType({ label: 'router' }), 'default');
assert.ok(node.includes("nodeType === 'network'"), 'network device nodes draw a network symbol');

const editorContext = {
    window: { WMNG: { EditorState: {} } },
    document: { addEventListener() {}, querySelector() { return null; } },
    getDefaultNodeStyle() { return {}; },
};
vm.createContext(editorContext);
vm.runInContext(fs.readFileSync(path.join(root, 'resources/js/editor-canvas.js'), 'utf8'), editorContext);
assert.equal(editorContext.getNodeStyle({ deviceId: 42 }).shape, 'network');
assert.equal(editorContext.getNodeStyle({ deviceId: 42, label: 'core-router' }).shape, 'network');
assert.equal(editorContext.getNodeStyle({ deviceId: 42, meta: { shape: 'circle' } }).shape, 'circle');
assert.equal(editorContext.getNodeStyle({}).shape, 'circle');
assert.equal(editorContext.getNodeStyle({ meta: { shape: 'cloud' } }).shape, 'cloud');

const editorCloud = [];
const editorCloudCtx = {
    beginPath() {},
    moveTo(...args) { editorCloud.push(['moveTo', ...args]); },
    bezierCurveTo(...args) { editorCloud.push(['bezierCurveTo', ...args]); },
    closePath() { editorCloud.push(['closePath']); },
};
editorContext.traceNodeShape(editorCloudCtx, { x: 0, y: 0 }, 10, 'cloud');
const embedCloud = [];
const embedText = [];
const embedCloudCtx = new Proxy({}, {
    get(target, name) {
        if (name === 'fillText') return text => embedText.push(text);
        if (name === 'moveTo' || name === 'bezierCurveTo' || name === 'closePath') {
            return (...args) => embedCloud.push([name, ...args]);
        }
        return () => {};
    },
});
const embedCloudContext = {
    ctx: embedCloudCtx,
    svgExport: require('../resources/js/svg-export.js'),
    getNodeColor: () => '#123456',
    isWarningNode: () => false,
    defaultNodeStyle: {},
    userScale: 1,
    nodeGeoms: [],
};
vm.createContext(embedCloudContext);
vm.runInContext(functionBody(app, 'drawNode'), embedCloudContext);
embedCloudContext.drawNode({ id: 1, label: 'Internet', status: 'up', current_value: 12345, meta: { shape: 'cloud', size: 20 } });
assert.deepEqual(embedCloud, editorCloud, 'editor and embed use the same cloud outline');
assert.deepEqual(embedText, ['Internet'], 'node traffic is not drawn under the name');
assert.equal(embedCloudContext.nodeGeoms[0].r, 20, 'cloud hover area follows its size');
embedCloud.length = 0;
embedCloudContext.getNodeType = context.getNodeType;
embedCloudContext.drawNode({ id: 2, label: 'core-router', device_id: 42, status: 'up' });
assert.deepEqual(embedCloud[0], ['moveTo', -8, -7], 'router uses the network-device outline');
const paths = [];
const editorCanvas = {
    beginPath() {},
    rect(...args) { paths.push(['rect', ...args]); },
    moveTo(...args) { paths.push(['move', ...args]); },
    lineTo(...args) { paths.push(['line', ...args]); },
    stroke() {},
};
editorContext.traceNodeShape(editorCanvas, { x: 0, y: 0 }, 10, 'network');
editorContext.drawNetworkPorts(editorCanvas, { x: 0, y: 0 }, 10);
assert.equal(paths[0][0], 'rect');
assert.equal(paths.filter(path => path[0] === 'line').length, 4);

// --- LAN-274: export button and download ---

assert.match(view, /<button[^>]*type="button"[^>]*id="export-svg"[^>]*aria-label="[^"]+"[^>]*>Export SVG<\/button>/, 'Export SVG is a named button');
assert.match(view, /<button[^>]*id="export-svg"[^>]*class="btn btn-light btn-sm"/, 'matches the PNG button style');
const svgModuleAt = view.indexOf("Asset::url('js/svg-export.js')");
const appModuleAt = view.indexOf("Asset::url('js/embed-app.js')");
assert.ok(svgModuleAt !== -1, 'svg-export.js is loaded');
assert.ok(svgModuleAt < appModuleAt, 'helpers load before embed-app.js');
assert.ok(app.includes('function exportSVG()'), 'export handler exists');
assert.ok(app.includes("new Blob([svg], { type: 'image/svg+xml"), 'downloads an SVG blob');
assert.ok(app.includes('a.download = `weathermap-${mapId}.svg`'), 'filename is weathermap-<mapId>.svg');
assert.ok(app.includes("document.getElementById('export-svg')"), 'button is wired');
assert.ok(app.includes("document.getElementById('export-svg')") && app.includes('addEventListener(\'click\', exportSVG)'), 'click handler attached');

// --- Docs ---

assert.ok(/PNG\/SVG export/.test(docs) && /weathermap-<mapId>\.svg/.test(docs), 'docs document the PNG/SVG export');
assert.ok(/1500/.test(docs), 'docs mention the particle cap');
assert.ok(/metrics=0/.test(docs), 'docs mention metrics=0');

console.log('PASS: particle budget, node labels, SVG export button and docs');
