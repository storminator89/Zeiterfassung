const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {createHash} = require('node:crypto');

const app = path.resolve(__dirname, '..');
const web = path.join(app, 'framework/public');

function distribution(parent) {
    const versions = fs.readdirSync(parent, {withFileTypes: true}).filter(entry => entry.isDirectory());
    assert.equal(versions.length, 1, parent);
    return path.join(parent, versions[0].name);
}

function provenance(folder) {
    return JSON.parse(fs.readFileSync(path.join(folder, 'provenance.json'), 'utf8'));
}

function checkFile(folder, file, {sha256, bytes}) {
    const content = fs.readFileSync(path.join(folder, file));
    assert.equal(createHash('sha256').update(content).digest('hex'), sha256, file);
    if (bytes !== undefined) assert.equal(content.length, bytes, file);
}

test('Browser files and license notices match their distribution records', () => {
    const chart = distribution(path.join(web, 'assets/vendor/chartjs'));
    for (const folder of [chart, path.join(app, 'swagger-ui')]) {
        for (const [file, info] of Object.entries(provenance(folder).files)) checkFile(folder, file, info);
    }
    const calendar = distribution(path.join(web, 'vendor/fullcalendar'));
    const record = provenance(calendar);
    for (const info of record.files) checkFile(calendar, info.path, info);
    const client = fs.readFileSync(path.join(web, 'assets/js/chrono-calendar.js'), 'utf8');
    assert.ok(client.includes("window.FullCalendar.version !== '" + record.package.version + "'"));
    const tabler = distribution(path.join(web, 'assets/vendor/tabler'));
    checkFile(tabler, 'tabler.min.css', provenance(tabler));
    const icons = distribution(path.join(web, 'assets/vendor/tabler-icons'));
    checkFile(icons, 'icons.svg', {sha256: provenance(icons).sprite_sha256});
    const symbols = fs.readFileSync(path.join(icons, 'icons.svg'), 'utf8');
    assert.deepEqual([...symbols.matchAll(/<symbol id="([^"]+)"/g)].map(m => m[1]),
        provenance(icons).icons.map(item => item.name));
});

test('Both API documentation pages load the same five local files with matching integrity hashes', () => {
    for (const name of ['apidoc.html', 'swagger-ui/index.html']) {
        const html = fs.readFileSync(path.join(app, name), 'utf8');
        const sources = [...html.matchAll(/(?:src|href)="([^"]+)" integrity="sha384-([^"]+)"/g)];
        assert.equal(sources.length, 5);
        for (const [, url, expected] of sources) {
            const file = path.resolve(app, path.dirname(name), url);
            assert.equal(path.dirname(file), path.join(app, 'swagger-ui'));
            assert.equal(createHash('sha384').update(fs.readFileSync(file)).digest('base64'), expected, url);
        }
    }
});
