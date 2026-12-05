'use strict';

// Run buttons for the tutorial's php fences. They are opt-in: a fence
// earns one when it is marked with a data-run attribute (kramdown IAL
// `{: data-run="" }`, the same convention as data-copy and data-file), and
// every marked fence is held to its promise by the test suite — it
// parses, runs to a zero exit code, and prints something.
//
// The snippet runs in the visitor's browser, in a Web Worker, on a PHP
// compiled to WebAssembly (loaded on the first click, from jsDelivr or, for
// PHP 8.6, from this site, so a reader who never runs anything pays
// nothing). Every runnable example
// carries its own version select in its control band — changing the engine
// never means scrolling away from the example — and the selects move
// together: they are one choice, written beside every Run. Each output
// panel captions itself with the engine that answered, because on a regex
// site the PCRE2 build decides what the answer means.

(function () {
  var blocks = Array.prototype.slice.call(document.querySelectorAll('main [data-run]'));
  if (blocks.length === 0) {
    return;
  }

  // The worker is cache-busted with the same build stamp as this script's
  // own src — the two files change together or not at all.
  var ownTag = document.querySelector('script[src*="run.js"]');
  var assetVersion = ownTag && ownTag.src.split('?v=')[1] || '';

  var BOOT_TIMEOUT_MS = 60000; // the first click also downloads the engine
  var RUN_TIMEOUT_MS = 4000;   // a snippet still running after this is stopped

  var VERSIONS = ['8.0', '8.1', '8.2', '8.3', '8.4', '8.5', '8.6'];
  var DEFAULT_VERSION = '8.4';
  // An example marked data-run="library" runs on the library, which needs
  // PHP 8.1: its select offers no older engine, and a choice of 8.0 made
  // elsewhere shows there as 8.1 without being overwritten.
  var LIBRARY_FLOOR = '8.1';
  var BUNDLE_URL = '/assets/playground/bundle.json';
  var STORAGE_KEY = 'php-version';

  // Lucide's play and loader-circle, vendored under /assets/icons/lucide/
  // as every icon of the site is: a filled triangle runs, as it does in
  // the playground's debugger, and the circle turns while the engine works.
  var ICONS = {
    run: '<path d="M5 5a2 2 0 0 1 3.008-1.728l11.997 6.998a2 2 0 0 1 .003 3.458l-12 7A2 2 0 0 1 5 19z" />',
    running: '<path d="M21 12a9 9 0 1 1-6.219-8.56" />'
  };

  // The glyph is for the eye, the word carries the meaning.
  function label(button, key, text) {
    var parsed = new DOMParser().parseFromString('<svg xmlns="http://www.w3.org/2000/svg">' + ICONS[key] + '</svg>', 'image/svg+xml');
    var icon = document.importNode(parsed.documentElement, true);
    icon.setAttribute('class', 'icon');
    icon.setAttribute('viewBox', '0 0 24 24');
    icon.setAttribute('aria-hidden', 'true');
    icon.setAttribute('focusable', 'false');
    var words = document.createElement('span');
    words.className = 'btn-label';
    words.textContent = text;
    button.replaceChildren(icon, words);
  }

  var worker = null;
  var nextId = 1;
  var busy = false;
  var selects = [];

  var stored = null;
  try {
    stored = localStorage.getItem(STORAGE_KEY);
  } catch (error) {/* private mode keeps the default */}
  var chosen = -1 !== VERSIONS.indexOf(stored) ? stored : DEFAULT_VERSION;

  var status = document.createElement('p');
  status.className = 'visually-hidden';
  status.setAttribute('role', 'status');
  status.setAttribute('aria-live', 'polite');
  document.body.appendChild(status);

  function announce(message) {
    status.textContent = '';
    window.setTimeout(function () {
      status.textContent = message;
    }, 50);
  }

  function createWorker() {
    // A browser without module workers keeps the documentation as it was.
    try {
      return new Worker('/assets/js/run-worker.js' + (assetVersion ? '?v=' + assetVersion : ''), { type: 'module' });
    } catch (error) {
      return null;
    }
  }

  function runTimers() {
    var boot = null;
    var guard = null;
    return {
      armBoot: function (onBootTimeout) {
        boot = window.setTimeout(onBootTimeout, BOOT_TIMEOUT_MS);
      },
      armRun: function (onRunTimeout) {
        window.clearTimeout(boot);
        guard = window.setTimeout(onRunTimeout, RUN_TIMEOUT_MS);
      },
      clear: function () {
        window.clearTimeout(boot);
        window.clearTimeout(guard);
      },
    };
  }

  function killWorker() {
    if (worker) {
      worker.terminate();
      worker = null;
    }
  }

  // Versions compare as numbers, part by part: "8.10" is newer than "8.9".
  function older(value, than) {
    var a = value.split('.').map(Number);
    var b = than.split('.').map(Number);
    return a[0] < b[0] || (a[0] === b[0] && a[1] < b[1]);
  }

  function shown(value, library) {
    return library && older(value, LIBRARY_FLOOR) ? LIBRARY_FLOOR : value;
  }

  function makeRunnable(container, index) {
    var code = container.querySelector('code');
    if (!code || container.querySelector('.run-btn')) {
      return;
    }
    var button = document.createElement('button');
    button.type = 'button';
    button.className = 'run-btn';
    label(button, 'run', 'Run');
    button.setAttribute('aria-label', 'Run this example');
    container.classList.add('has-run');
    container.appendChild(button);

    // The engine choice, beside the button it applies to. One select per
    // example, all showing the same choice: moving one moves them all, and
    // the choice persists across the track's pages. It applies to the next
    // Run press — an already-open panel is not silently re-run.
    var library = container.getAttribute('data-run') === 'library';
    var version = document.createElement('select');
    version.className = 'run-version';
    version.setAttribute('aria-label', 'PHP version for this example');
    VERSIONS.forEach(function (value) {
      if (library && older(value, LIBRARY_FLOOR)) {
        return;
      }
      var option = document.createElement('option');
      option.value = value;
      option.textContent = 'PHP ' + value;
      version.appendChild(option);
    });
    version.value = shown(chosen, library);
    version.addEventListener('change', function () {
      chosen = version.value;
      try {
        localStorage.setItem(STORAGE_KEY, chosen);
      } catch (error) {/* the choice simply does not persist */}
      selects.forEach(function (other) {
        other.select.value = shown(chosen, other.library);
      });
    });
    selects.push({ select: version, library: library });
    container.appendChild(version);

    var panel = document.createElement('div');
    panel.className = 'run-out';
    panel.hidden = true;
    panel.setAttribute('role', 'status');
    panel.setAttribute('aria-live', 'polite');
    panel.setAttribute('aria-label', 'Output of example ' + (index + 1));
    var meta = document.createElement('p');
    meta.className = 'run-meta';
    var out = document.createElement('pre');
    out.className = 'run-stdout';
    var err = document.createElement('pre');
    err.className = 'run-stderr';
    panel.appendChild(meta);
    panel.appendChild(out);
    panel.appendChild(err);
    container.parentNode.insertBefore(panel, container.nextSibling);

    var timers = runTimers();

    button.addEventListener('click', function () {
      if (busy) {
        announce('Another example is still running.');
        return;
      }
      busy = true;
      button.disabled = true;
      label(button, 'running', 'Running…');
      meta.textContent = library ? 'loading the PHP engine and the library (first run only)…' : 'loading the PHP engine (first run only)…';
      out.textContent = '';
      err.textContent = '';
      panel.hidden = false;
      panel.setAttribute('aria-busy', 'true');

      var id = nextId++;
      var stdout = '';
      var stderr = '';

      var stop = function (message, stopped) {
        timers.clear();
        if (worker) {
          worker.removeEventListener('message', onMessage);
        }
        busy = false;
        button.disabled = false;
        label(button, 'run', 'Run');
        button.removeAttribute('aria-busy');
        panel.removeAttribute('aria-busy');
        if (message) {
          err.textContent = stderr += message;
        }
        announce(stopped ? 'The example was stopped: it was still running.' : 'The example finished.');
      };

      var onMessage = function (event) {
        var message = event.data;
        if (!message || message.id !== id) {
          return;
        }
        if (message.type === 'ready') {
          meta.textContent = 'running on PHP ' + version.value + '…';
          timers.armRun(function () {
            killWorker();
            stop('stopped: still running after ' + RUN_TIMEOUT_MS / 1000 + ' s\n', true);
          });
          return;
        }
        if (message.type === 'stdout') {
          stdout += message.chunk;
          out.textContent = stdout;
          return;
        }
        if (message.type === 'stderr') {
          stderr += message.chunk;
          err.textContent = stderr;
          return;
        }
        if (message.type === 'meta') {
          meta.textContent = 'PHP ' + message.php + ' · PCRE2 ' + message.pcre;
          return;
        }
        if (message.type === 'fatal') {
          stop(String(message.message) + '\n', false);
          return;
        }
        if (message.type === 'done') {
          stop(message.exitCode === 0 ? null : 'exit code ' + message.exitCode + '\n', false);
        }
      };

      if (!worker) {
        worker = createWorker();
        if (!worker) {
          busy = false;
          button.disabled = false;
          label(button, 'run', 'Run');
          panel.hidden = true;
          announce('This browser cannot run the examples.');
          return;
        }
      }
      worker.addEventListener('message', onMessage);
      timers.armBoot(function () {
        killWorker();
        stop('stopped: the engine did not load in time\n', false);
      });

      var source = code.innerText;
      worker.postMessage({ id: id, type: 'run', code: source, version: version.value, library: library, bundleUrl: BUNDLE_URL });
    });
  }

  blocks.forEach(function (container, index) {
    makeRunnable(container, index);
  });
})();
