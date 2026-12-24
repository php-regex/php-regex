'use strict';

// The PHP engine behind the tutorial's Run buttons and the home page's
// playground: a PHP compiled to WebAssembly (php-wasm 0.2.0, Apache-2.0),
// pinned and loaded from jsDelivr the first time a visitor asks for a run.
// PHP 8.6, which php-wasm 0.2.0 does not publish, is built from its sources
// with 8.6.0 added (wasm/php-wasm/) and served by this site, same-origin.
// It lives in this dedicated worker so a runaway snippet (catastrophic
// backtracking, a stray while (true)) hangs only itself — the page owns the
// watchdog and may terminate this worker at any moment.
//
// Two protocols share the engine cache:
//
//   run                a tutorial snippet, streamed to the page as it prints
//   analyze/match/
//   lint/describe/
//   trace-input        the playground: PHPRegex itself is written into the
//                      engine's filesystem, once per PHP version, and a
//                      driver answers each request with one JSON document
//                      (trace-input reads the pattern's delimiters for the
//                      step debugger, whose trace runs in trace-worker.js)
//
// A playground instance differs from a run instance (the mbstring extension,
// the library, a backtrack limit), so the two are cached apart: a page uses
// one or the other, never both.

// The web build of the engine registers a WebAudio unlock listener on
// `document` while booting, even inside a worker where `document` does not
// exist, and probes `window` for features a snippet never touches. No-op
// stand-ins are enough: the runner uses no canvas, no audio, and the
// feature probes degrade to "absent". `close` is the exception — a PHP
// exit path reaching window.close() must not terminate the runner.
if (typeof document === 'undefined') {
  self.document = {
    addEventListener() {},
    removeEventListener() {},
    getElementById() { return null; },
    getElementsByTagName() { return []; },
    currentScript: null,
  };
}
if (typeof window === 'undefined') {
  self.window = self;
  self.close = function () {};
}

const RUNTIME = 'https://cdn.jsdelivr.net/npm/php-wasm@0.2.0/PhpWeb.mjs';
// The real mbstring, which the library requires and the engine does not
// ship: one shared object per PHP version, pinned with the engine.
const MBSTRING = 'https://cdn.jsdelivr.net/npm/php-wasm-mbstring@0.2.0/index.mjs';
// The versions built here, beside the page: the same two packages, the same
// module API, every file pinned by wasm/php-wasm/manifest.json.
const BUILT_HERE = {
  '8.6': {
    runtime: new URL('../php-wasm/PhpWeb.mjs', import.meta.url).href,
    mbstring: new URL('../php-wasm-mbstring/index.mjs', import.meta.url).href,
  },
};
// The oldest engine the library itself runs on: a request for an older PHP
// is analysed here, judged for the older engine, and matched there.
const ANALYSIS_FLOOR = '8.1';
const ANALYSIS_FALLBACK = '8.4';
// Where the bundle lands in the engine's filesystem; the driver and the
// runnable examples' class loader (autoload.php) find the library in the
// "src" directory beside it.
const LIBRARY_DIR = '/lib';
const INPUT_FILE = '/tmp/in.json';
const ENVELOPE = /\x1e([\s\S]*)\x1e/;

const runtimes = new Map();     // PhpWeb.mjs URL -> the PhpWeb class it exports
const mbstrings = new Map();    // index.mjs URL -> the mbstring extension it exports
let bundle = null;             // the parsed bundle, fetched once
const instances = new Map();   // "run:8.4" | "play:8.4" | "lib:8.4" -> runtime instance
const engines = new Map();     // PHP version -> { php, pcre } caption
const spent = new WeakSet();   // the runtime instances an example ran on
let job = null;                // the run in flight: { id, capturing, metaOut }

function attach(php) {
  php.addEventListener('output', (event) => {
    const chunk = Array.isArray(event.detail) ? event.detail.join('') : String(event.detail || '');
    if (!job) {
      return;
    }
    if (job.capturing) {
      job.metaOut += chunk;
    } else {
      self.postMessage({ id: job.id, type: 'stdout', chunk: chunk });
    }
  });
  php.addEventListener('error', (event) => {
    const chunk = Array.isArray(event.detail) ? event.detail.join('') : String(event.detail || '');
    if (job && !job.capturing) {
      self.postMessage({ id: job.id, type: 'stderr', chunk: chunk });
    }
  });
}

// The engine of one version: from this site when it is built here, from
// jsDelivr otherwise.
async function runtime(version) {
  const url = BUILT_HERE[version] ? BUILT_HERE[version].runtime : RUNTIME;
  if (!runtimes.has(url)) {
    runtimes.set(url, (await import(url)).PhpWeb);
  }
  return runtimes.get(url);
}

async function mbstringFor(version) {
  const url = BUILT_HERE[version] ? BUILT_HERE[version].mbstring : MBSTRING;
  if (!mbstrings.has(url)) {
    mbstrings.set(url, (await import(url)).default);
  }
  return mbstrings.get(url);
}

async function instance(version) {
  const key = 'run:' + version;
  if (!instances.has(key)) {
    const Web = await runtime(version);
    const php = new Web({ version: version });
    attach(php);
    instances.set(key, php);
  }
  return instances.get(key);
}

// One extra run per version, cached: the caption that tells the reader
// which engine answered — the PHP build and the PCRE2 it bundles.
async function caption(version, php) {
  if (!engines.has(version)) {
    job.capturing = true;
    job.metaOut = '';
    await php.run('<?php echo PHP_VERSION, PHP_EOL, PCRE_VERSION;');
    job.capturing = false;
    const versions = job.metaOut.trim().split(/\r?\n/);
    engines.set(version, {
      php: versions[0] || version,
      pcre: (versions[1] || '').split(' ')[0],
    });
  }
  return engines.get(version);
}

// An example that uses the library: the engine with mbstring and the
// library's sources, and the class loader alone — never the playground's
// driver, so an example cannot disturb the playground's own instance.
async function libraryInstance(version, bundleUrl, id) {
  const key = 'lib:' + version;
  if (!instances.has(key)) {
    progress(id, 'engine');
    const Web = await runtime(version);
    const mbstring = await mbstringFor(version);
    const php = new Web({ version: version, sharedLibs: [mbstring] });
    attach(php);

    progress(id, 'library');
    const files = (await loadBundle(bundleUrl)).files;
    const FS = (await php.binary).FS;
    for (const path of Object.keys(files)) {
      const target = LIBRARY_DIR + '/' + path;
      FS.createPath('/', target.substring(1, target.lastIndexOf('/')));
      FS.writeFile(target, files[path]);
    }

    progress(id, 'bootstrap');
    await registerClassLoader(php);
    instances.set(key, php);
  }
  return instances.get(key);
}

// The class loader is registered in a run of its own, and stays for the
// example's, which is then run untouched: a declare() or a namespace stays
// its first statement.
async function registerClassLoader(php) {
  await php.run('<?php require "' + LIBRARY_DIR + '/autoload.php";');
}

// What an example declares stays in the engine's memory, and PHP refuses to
// declare a class or a function twice: PHP starts anew before the next one,
// on the same files, and the class loader is registered again.
async function startAnew(php, library) {
  if (spent.has(php)) {
    await php.refresh();
    if (library) {
      await registerClassLoader(php);
    }
  }
  spent.add(php);
}

async function run(message) {
  const id = message.id;
  job = { id: id, capturing: false, metaOut: '' };
  try {
    const php = message.library
      ? await libraryInstance(message.version, message.bundleUrl, id)
      : await instance(message.version);
    await startAnew(php, message.library);
    self.postMessage({ id: id, type: 'ready' });

    // The fences carry no opening tag; a full script keeps its own.
    const opensPhp = /^\s*<\?php/.test(message.code);
    const source = opensPhp ? message.code : '<?php\n\n' + message.code + '\n';
    const exitCode = await php.run(source);

    // Sent before the run's own completion, so the panel is never left on
    // "running" once the button comes back.
    const engine = await caption(message.version, php);
    self.postMessage({ id: id, type: 'meta', php: engine.php, pcre: engine.pcre });
    self.postMessage({ id: id, type: 'done', exitCode: exitCode });
  } catch (error) {
    self.postMessage({ id: id, type: 'fatal', message: String((error && error.message) || error) });
  }
}

// ---------------------------------------------------------------------------
// The playground
// ---------------------------------------------------------------------------

async function loadBundle(url) {
  if (!bundle) {
    const response = await fetch(url);
    if (!response.ok) {
      throw new Error('the library bundle could not be loaded (HTTP ' + response.status + ')');
    }
    bundle = await response.json();
  }
  return bundle;
}

function progress(id, stage) {
  self.postMessage({ id: id, type: 'progress', stage: stage });
}

// A playground instance: the engine with mbstring, the library and the
// driver in its filesystem, the driver included once. The engine keeps
// state between runs, so the library compiles once per instance.
async function playground(version, bundleUrl, id) {
  const key = 'play:' + version;
  if (instances.has(key)) {
    return instances.get(key);
  }

  progress(id, 'engine');
  const Web = await runtime(version);
  const mbstring = await mbstringFor(version);
  const php = new Web({
    version: version,
    sharedLibs: [mbstring],
    ini: 'pcre.backtrack_limit=1000000',
  });
  attach(php);

  progress(id, 'library');
  const files = (await loadBundle(bundleUrl)).files;
  const binary = await php.binary;
  const FS = binary.FS;
  for (const path of Object.keys(files)) {
    const target = LIBRARY_DIR + '/' + path;
    FS.createPath('/', target.substring(1, target.lastIndexOf('/')));
    FS.writeFile(target, files[path]);
  }
  if (!FS.analyzePath('/tmp').exists) {
    FS.mkdir('/tmp');
  }

  progress(id, 'bootstrap');
  job.capturing = true;
  job.metaOut = '';
  await php.run('<?php require "' + LIBRARY_DIR + '/driver.php";');
  job.capturing = false;

  instances.set(key, php);
  return php;
}

// One request to the driver: the input written to a file (never into PHP
// source), the answer read back from the envelope.
async function ask(php, input) {
  const FS = (await php.binary).FS;
  FS.writeFile(INPUT_FILE, JSON.stringify(input));
  job.capturing = true;
  job.metaOut = '';
  await php.run('<?php echo phpregex_playground_run("' + INPUT_FILE + '");');
  job.capturing = false;
  const found = ENVELOPE.exec(job.metaOut);
  if (!found) {
    throw new Error('the engine gave no answer' + (job.metaOut.trim() ? ': ' + job.metaOut.trim().slice(0, 300) : ''));
  }
  return JSON.parse(found[1]);
}

function analysisVersion(version) {
  return version >= ANALYSIS_FLOOR ? version : ANALYSIS_FALLBACK;
}

// The analysis goes to an engine the library runs on, judged for the
// engine the page shows; the match goes to that engine itself.
async function analyze(message) {
  const id = message.id;
  job = { id: id, capturing: false, metaOut: '' };
  try {
    const version = message.version;
    const analysisOn = analysisVersion(version);
    const analyser = await playground(analysisOn, message.bundleUrl, id);
    const input = { op: 'analyze', regex: message.regex, subject: message.subject, match: false };
    if (analysisOn !== version) {
      const engine = await caption(version, await playground(version, message.bundleUrl, id));
      input.target = { php: engine.php, pcre: engine.pcre };
    }
    self.postMessage({ id: id, type: 'ready' });
    const payload = await ask(analyser, input);
    self.postMessage({ id: id, type: 'result', payload: payload, manifest: bundle ? bundle.manifest : null });
  } catch (error) {
    self.postMessage({ id: id, type: 'fatal', message: String((error && error.message) || error) });
  }
}

// An engine-only request on the engine the page shows: the check, like
// the match, runs where the library does not.
async function engineRequest(message, input) {
  const id = message.id;
  job = { id: id, capturing: false, metaOut: '' };
  try {
    const matcher = await playground(message.version, message.bundleUrl, id);
    self.postMessage({ id: id, type: 'ready' });
    const payload = await ask(matcher, input);
    self.postMessage({ id: id, type: 'result', payload: payload, manifest: bundle ? bundle.manifest : null });
  } catch (error) {
    self.postMessage({ id: id, type: 'fatal', message: String((error && error.message) || error) });
  }
}

async function match(message) {
  const id = message.id;
  job = { id: id, capturing: false, metaOut: '' };
  try {
    const matcher = await playground(message.version, message.bundleUrl, id);
    self.postMessage({ id: id, type: 'ready' });
    // The call the visitor wrote rides with the pattern and the text: the
    // function, the flags ticked for it, the replacement and the limit,
    // each as the page sends it. Absent, the driver runs preg_match_all()
    // as it always did.
    const input = { op: 'match', regex: message.regex, subject: message.subject };
    for (const key of ['function', 'flags', 'replacement', 'limit']) {
      if (message[key] !== undefined) {
        input[key] = message[key];
      }
    }
    const payload = await ask(matcher, input);
    self.postMessage({ id: id, type: 'result', payload: payload, manifest: bundle ? bundle.manifest : null });
  } catch (error) {
    self.postMessage({ id: id, type: 'fatal', message: String((error && error.message) || error) });
  }
}

// lint and describe always go to the analysing engine, judged for the
// engine the page shows.
async function analysisRequest(message, input) {
  const id = message.id;
  job = { id: id, capturing: false, metaOut: '' };
  try {
    const version = message.version;
    const analysisOn = analysisVersion(version);
    const analyser = await playground(analysisOn, message.bundleUrl, id);
    if (analysisOn !== version) {
      const engine = await caption(version, await playground(version, message.bundleUrl, id));
      input.target = { php: engine.php, pcre: engine.pcre };
    }
    self.postMessage({ id: id, type: 'ready' });
    const payload = await ask(analyser, input);
    self.postMessage({ id: id, type: 'result', payload: payload, manifest: bundle ? bundle.manifest : null });
  } catch (error) {
    self.postMessage({ id: id, type: 'fatal', message: String((error && error.message) || error) });
  }
}

self.onmessage = async (event) => {
  const message = event.data;
  if (!message || typeof message.type !== 'string') {
    return;
  }
  switch (message.type) {
    case 'run':
      await run(message);
      return;
    case 'analyze':
      await analyze(message);
      return;
    case 'match':
      await match(message);
      return;
    case 'lint':
      await analysisRequest(message, { op: 'lint', regex: message.regex });
      return;
    case 'describe':
      await analysisRequest(message, { op: 'describe', regex: message.regex, index: message.index });
      return;
    // The tools: the library answers on the analysing engine, judged for
    // the engine the page shows; the check runs on that engine itself.
    case 'format':
      await analysisRequest(message, { op: 'format', regex: message.regex, width: message.width, compact: message.compact === true });
      return;
    case 'redos':
      await analysisRequest(message, { op: 'redos', regex: message.regex, mode: message.mode });
      return;
    case 'transpile':
      await analysisRequest(message, { op: 'transpile', regex: message.regex, dialect: message.dialect, pythonVersion: message.pythonVersion, rustRegexVersion: message.rustRegexVersion });
      return;
    case 'samples':
      await analysisRequest(message, { op: 'samples', regex: message.regex });
      return;
    // The drawing of a pattern: the library draws it on the analysing
    // engine, judged for the engine the page shows.
    case 'diagram':
      await analysisRequest(message, { op: 'diagram', regex: message.regex });
      return;
    // Two patterns against each other: the library compares them on the
    // analysing engine, judged for the engine the page shows — on PHP 8.0,
    // where the library does not run, the target is named as for every
    // other tool, and the driver refuses a comparison for an engine other
    // than the one that answers.
    case 'compare':
      await analysisRequest(message, { op: 'compare', left: message.left, right: message.right });
      return;
    case 'export':
      await analysisRequest(message, { op: 'export', regex: message.regex, subjects: message.subjects, checks: message.checks });
      return;
    case 'check':
      await engineRequest(message, { op: 'check', regex: message.regex, subjects: message.subjects });
      return;
    // The step debugger's input: PHP's delimiter rules, read by the library
    // on the analysing engine, judged for the engine the page shows; the
    // trace itself never comes through here.
    case 'trace-input':
      await analysisRequest(message, { op: 'trace-input', regex: message.regex, subject: message.subject });
      return;
    // The patterns of a PHP call pasted in the pattern field: the library
    // reads them by tokens on the analysing engine, as it reads a pattern.
    // The code rides in the input file, never in PHP source.
    case 'extract':
      await analysisRequest(message, { op: 'extract', code: message.code });
      return;
  }
};

self.addEventListener('error', (event) => {
  self.postMessage({ id: job ? job.id : 0, type: 'fatal', message: 'engine error: ' + event.message + ' @ ' + event.filename + ':' + event.lineno });
});
self.addEventListener('unhandledrejection', (event) => {
  self.postMessage({ id: job ? job.id : 0, type: 'fatal', message: 'engine rejection: ' + String(event.reason) });
});
