---
layout: landing
title: "nikic/FastRoute: 3 regex findings"
description: "PHPRegex on nikic/FastRoute: 0 failures and 3 warnings in its regular expressions, judged for PHP 8.1 and PCRE2 10.39."
permalink: /findings/nikic/FastRoute/
findings_repo: nikic/FastRoute
findings_slug: nikic__FastRoute
findings_count: 3
findings_fail: 0
findings_warn: 3
findings_php: "8.1"
findings_pcre: "10.39"
findings_committed: 2026-11-19
findings_rank: 160
image: /assets/img/findings-social.png
image_alt: "PHPRegex findings: what the linter reports on real open-source PHP."
finding_pattern: "~\\{\n    \\s* ([a-zA-Z_][a-zA-Z0-9_-]*) \\s*\n    (?:\n        : \\s* ([^{}]*(?:\\{(?-1)\\}[^{}]*)*)\n    )?\n\\}(*SKIP)(*F) | \\[~x"
finding_card: "<div class=\"pg-finding-head\"><a class=\"pg-finding-avatar\" href=\"https://github.com/nikic\"><img src=\"/assets/findings/avatars/nikic.png\" alt=\"nikic on GitHub\" width=\"24\" height=\"24\"></a><span class=\"pg-finding-repo\">nikic/FastRoute</span><a class=\"pg-snippet-permalink\" href=\"https://github.com/nikic/FastRoute/blob/7bf572c21c879f53a70c8d53cc8f9b41e2b0b423/src/RouteParser/Std.php#L62-L68\">View on GitHub at 7bf572c</a></div><p class=\"pg-finding-target\"><span class=\"visually-hidden\">Judged for </span><span class=\"pg-finding-engine\">PHP 8.1</span><span class=\"pg-finding-engine\">PCRE2 10.39</span><span class=\"pg-finding-asof\">composer.json require.php · code as of 2026-11-19</span></p><p class=\"pg-snippet-file\">src/RouteParser/Std.php:65 · preg_split()</p><pre class=\"pg-snippet\" aria-label=\"The code at the clone's commit\"><span class=\"pg-snippet-line\"><span class=\"pg-snippet-number\">62</span>        $numOptionals = strlen($route) - strlen($routeWithoutClosingOptionals);</span><span class=\"pg-snippet-line\"><span class=\"pg-snippet-number\">63</span></span><span class=\"pg-snippet-line\"><span class=\"pg-snippet-number\">64</span>        // Split on [ while skipping placeholders</span><span class=\"pg-snippet-line is-focus\"><span class=\"pg-snippet-number\">65</span>        $segments = preg_split(&#039;~&#039; . self::VARIABLE_REGEX . &#039;(*SKIP)(*F) | \\[~x&#039;, $routeWithoutClosingOptionals);</span><span class=\"pg-snippet-line\"><span class=\"pg-snippet-number\">66</span>        assert(is_array($segments));</span><span class=\"pg-snippet-line\"><span class=\"pg-snippet-number\">67</span></span><span class=\"pg-snippet-line\"><span class=\"pg-snippet-number\">68</span>        if ($numOptionals !== count($segments) - 1) &#123;</span></pre><ul class=\"pg-finding-issues\"><li class=\"pg-finding-issue-row is-warn\"><span class=\"pg-finding-level\">WARN</span><span class=\"pg-finding-message\">Polynomial backtracking, degree 2 or more (proven). Severity: CRITICAL, confidence: MEDIUM.</span><span class=\"pg-finding-hint\">Attack: &quot;&#123;A:&quot; . &quot; &quot; x n The risky part is: \\s* Hotspot offsets: 59-62 Suggested (verify behavior): Make the risky part possessive, or wrap it in an atomic group (?&gt;...), where no match needs it to give back what it read: the loops after it then read the attack once.</span><a class=\"pg-finding-rule\" href=\"https://php-regex.com/reference/rules/catastrophic-backtracking/\">regex.lint.redos</a></li></ul><div class=\"pg-rewrite\" hidden><p class=\"pg-rewrite-title\">Suggested rewrite, by the optimizer</p><pre class=\"pg-rewrite-diff\"></pre></div><p class=\"pg-witness\" hidden></p><p class=\"pg-finding-outcome\" hidden></p>"
---

{% include finding.html %}

<section class="findings-list" aria-labelledby="findings-list-title"><h2 id="findings-list-title">3 findings</h2><p class="findings-list-lead">What the linter reports on the code at the commit named above. A finding opens in the tool.</p><ol class="findings-rows"><li class="finding-row is-warn" id="finding-f-a51ba7eeb0"><p class="finding-row-head"><span class="finding-row-level">WARN</span><code class="finding-row-place">src/RouteParser/Std.php:65</code><a class="finding-row-replay" href="#f-a51ba7eeb0">Replay</a></p><code class="finding-row-pattern">~\&#123;
    \s* ([a-zA-Z_][a-zA-Z0-9_-]*) \s*
    (?:
        : \s* ([^&#123;&#125;]*(?:\&#123;(?-1)\&#125;[^&#123;&#125;]*)*)
    )?
\&#125;(*SKIP)(*F) | \[~x</code><ul class="finding-row-issues"><li><a class="finding-row-rule" href="/reference/rules/catastrophic-backtracking/">regex.lint.redos</a> <span class="finding-row-message">Polynomial backtracking, degree 2 or more (proven). Severity: CRITICAL, confidence: MEDIUM.</span></li></ul></li><li class="finding-row is-warn" id="finding-f-9514dec2f7"><p class="finding-row-head"><span class="finding-row-level">WARN</span><code class="finding-row-place">src/RouteParser/Std.php:70</code><a class="finding-row-replay" href="#f-9514dec2f7">Replay</a></p><code class="finding-row-pattern">~\&#123;
    \s* ([a-zA-Z_][a-zA-Z0-9_-]*) \s*
    (?:
        : \s* ([^&#123;&#125;]*(?:\&#123;(?-1)\&#125;[^&#123;&#125;]*)*)
    )?
\&#125;(*SKIP)(*F) | \]~x</code><ul class="finding-row-issues"><li><a class="finding-row-rule" href="/reference/rules/catastrophic-backtracking/">regex.lint.redos</a> <span class="finding-row-message">Polynomial backtracking, degree 2 or more (proven). Severity: CRITICAL, confidence: MEDIUM.</span></li></ul></li><li class="finding-row is-warn" id="finding-f-7e094c5b4b"><p class="finding-row-head"><span class="finding-row-level">WARN</span><code class="finding-row-place">src/RouteParser/Std.php:99</code><a class="finding-row-replay" href="#f-7e094c5b4b">Replay</a></p><code class="finding-row-pattern">~\&#123;
    \s* ([a-zA-Z_][a-zA-Z0-9_-]*) \s*
    (?:
        : \s* ([^&#123;&#125;]*(?:\&#123;(?-1)\&#125;[^&#123;&#125;]*)*)
    )?
\&#125;~x</code><ul class="finding-row-issues"><li><a class="finding-row-rule" href="/reference/rules/catastrophic-backtracking/">regex.lint.redos</a> <span class="finding-row-message">Polynomial backtracking, degree 2 or more (proven). Severity: CRITICAL, confidence: MEDIUM.</span></li></ul></li></ol></section>
