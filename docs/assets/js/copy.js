'use strict';

// Copy buttons for code blocks. Every block written in a language earns
// one — a reader lands on a page to take its commands away. A plaintext
// or text fence is an illustration ("Pattern: /cat/ — Matches: …"), not
// something to paste: it earns one only when marked with a data-copy
// attribute (kramdown IAL `{: data-copy="" }`). An install block keeps its
// chip in the panel's own reserved corner (the panel reserves four rem of
// padding for the chip, the pre inside it has none). The outcome is
// announced through a page-level polite live region that is dedicated to
// this feature.

(function () {
  var blocks = document.querySelectorAll('main pre > code, .install code');
  if (blocks.length === 0) {
    return;
  }

  // The analytics hear a gesture by its name and its details, never a
  // text: the helper of the page says it, or nothing outside production.
  function track(name, params) {
    if (typeof window.phpregexTrack === 'function') {
      window.phpregexTrack(name, params);
    }
  }

  var status = document.createElement('p');
  status.className = 'visually-hidden';
  status.setAttribute('role', 'status');
  status.setAttribute('aria-live', 'polite');
  document.body.appendChild(status);

  // Lucide's copy and check, vendored under /assets/icons/lucide/ as every
  // icon of the site is: the chip says what it does in a glyph and a word,
  // and the glyph turns to a check once the code is on the clipboard.
  var ICONS = {
    copy: '<rect width="14" height="14" x="8" y="8" rx="2" ry="2" /><path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2" />',
    copied: '<path d="M20 6 9 17l-5-5" />'
  };

  // The glyph is for the eye, the word carries the meaning; the word sits
  // in its own span so the stylesheet can hold the chip's width steady
  // between "Copy" and "Copied".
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

  blocks.forEach(function (code) {
    // The chip is a child of the block, never of the scrolling pre. Inside
    // an install panel that is the panel itself — the panel reserves four
    // rem of padding for the chip, the pre inside it has none. And when
    // kramdown wrapped the fence, the wrapper is the block: a mask on the
    // pre (see the cut-edge rules in the stylesheet) would fade a chip
    // that lived inside it.
    var container = code.closest('.install') || code.closest('.highlighter-rouge') || code.closest('pre');
    if (!container || container.querySelector('.copy-btn')) {
      return;
    }
    var illustration = code.closest('.language-plaintext, .language-text');
    if (illustration && !container.closest('.install') && !container.closest('[data-copy]')) {
      return;
    }
    var button = document.createElement('button');
    button.type = 'button';
    button.className = 'copy-btn';
    button.setAttribute('aria-label', 'Copy code');
    label(button, 'copy', 'Copy');
    button.addEventListener('click', function () {
      run(code, button);
    });
    container.classList.add('has-copy');
    container.appendChild(button);
  });

  function run(code, button) {
    var text = code.innerText;
    var done = function (copied) {
      if (copied) {
        label(button, 'copied', 'Copied');
      } else {
        label(button, 'copy', 'Select manually');
      }
      if (copied) {
        button.setAttribute('data-copied', '');
        announce('Copied to clipboard');
        // An install command taken away is the one gesture of a reader on
        // their way to use the library: its package is what is said of it.
        if (code.closest('.install')) {
          var required = text.match(/composer require (?:--dev )?([A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+)/);
          track('install_copied', { package: required ? required[1] : '' });
        }
      } else {
        announce('Copy is unavailable, select the code manually.');
      }
      // One reset timer per button: copying a second block must not cut
      // the first button's "Copied" state short.
      window.clearTimeout(button._resetTimer);
      button._resetTimer = window.setTimeout(function () {
        label(button, 'copy', 'Copy');
        button.removeAttribute('data-copied');
      }, 2000);
    };

    if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
      // Non-secure contexts and denied permissions reject the promise.
      navigator.clipboard.writeText(text).then(function () {
        done(true);
      }, function () {
        done(false);
      });
    } else {
      done(false);
    }
  }

  function announce(message) {
    status.textContent = '';
    window.setTimeout(function () {
      status.textContent = message;
    }, 50);
  }

  // "Copy as Markdown": fetch the page's own source and put it on the
  // clipboard. The markdown sources are served next to their pages.
  document.addEventListener('click', function (event) {
    var button = event.target.closest('.copy-source');
    if (!button) {
      return;
    }
    var source = button.getAttribute('data-source');
    fetch(source).then(function (response) {
      if (!response.ok) {
        throw new Error('source HTTP ' + response.status);
      }
      return response.text();
    }).then(function (text) {
      if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
        return navigator.clipboard.writeText(text).then(function () {
          announce('Page copied as Markdown.');
        });
      }
      throw new Error('clipboard unavailable');
    }).catch(function () {
      announce('Copy is unavailable, the source is at ' + source + '.');
    });
  });
})();
