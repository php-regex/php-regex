---
layout: tutorial
description: 'Match sets of characters with [abc], ranges, negation, shorthand classes like \d and \w, and when to use them.'
head_title: "Character classes and escapes in a PHP regex"
---

# Chapter 2: Character Classes & Escapes

> **Goal:** Match *one* character from a specific set, or *anything except* a set.

---

## 1) What is a Character Class?

A **character class** lets you say: <q>match any one character from this group</q>.

Think of it like a multiple-choice question — only one answer is picked.

```text
Pattern: /[aeiou]/
Text:    "hello"
Matches: "e", "o"  (two separate matches — `preg_match_all()` finds both;
         `preg_match()` stops after the first one, "e")
```

The square brackets `[...]` define the set. The pattern matches **exactly one character** that is inside that set.

---

## 2) Matching From a Set

### List specific characters

Put characters between `[` and `]`:

```php
preg_match('/[aeiou]/', 'hello', $matches);
echo $matches[0], PHP_EOL; // e
preg_match('/[bcd]/', 'cat', $matches);
echo $matches[0], PHP_EOL; // c
```
{: data-run="" }

### Use ranges

To avoid listing every letter or digit, use `-` to define a range:

```php
preg_match('/[0-9]/', 'Age: 42', $matches);
echo $matches[0], PHP_EOL; // 4
preg_match('/[a-z]/', 'Hello', $matches);   // lowercase only
echo $matches[0], PHP_EOL; // e
preg_match('/[A-Z]/', 'Hello', $matches);
echo $matches[0], PHP_EOL; // H
```
{: data-run="" }

Ranges work based on character codes. For ASCII letters and digits this is fine. Avoid tricks like `[A-z]` — we'll see why later.

---

## 3) Negated Character Classes

Prefix with `^` inside the brackets to match **anything except** what's in the set:

```php
preg_match('/[^0-9]/', 'ABC123', $matches);      // stops at the first hit
echo $matches[0], PHP_EOL;                       // A
preg_match_all('/[^aeiou]/', 'apple', $matches); // every non-vowel
echo implode(', ', $matches[0]), PHP_EOL;        // p, p, l
```
{: data-run="" }

Here, `[^0-9]` means: <q>any single character that is not a digit</q>.

---

## 4) Escaping Inside Character Classes

Rules change a little inside `[...]`. Most characters lose their special meaning there.

- A `.` inside a class is a **literal dot**. No need to escape it.
- `]` is special — escape it with `\` if you want to match a literal `]`.
- `\` is still the escape character.
- `-` creates a range by default. Put it at the **start** or **end** of the class to match it literally.
- `^` only negates when it's the **first** character. Elsewhere it's literal.

```php
preg_match('/[.]/', 'a.b', $matches);
echo $matches[0], PHP_EOL;                // .
preg_match('/[abc-]/', 'a-b', $matches);  // 'a' or '-' (dash at end)
echo $matches[0], PHP_EOL;                // a
preg_match('/[-abc]/', '-abc', $matches); // '-' or 'a' (dash at start)
echo $matches[0], PHP_EOL;                // -
preg_match('/[\]]/', 'a]b', $matches);
echo $matches[0], PHP_EOL;                // ]
```
{: data-run="" }

Compare with outside a class: `/\./` matches a literal dot too, but inside `[.]` it's already literal.

---

## 5) Shorthand Character Classes

Typing `[0-9]`, `[a-zA-Z0-9_]` etc. gets repetitive. PCRE provides shorthands:

| Shorthand | Equivalent | Meaning |
|-----------|-------------|---------|
| `\d` | `[0-9]` | Any digit |
| `\D` | `[^0-9]` | Any non-digit |
| `\w` | `[a-zA-Z0-9_]` | Any <q>word</q> character (letters, digits, underscore) |
| `\W` | `[^a-zA-Z0-9_]` | Any non-word character |
| `\s` | `[ \t\r\n\f\v]` | Any whitespace (space, tab, newline, etc.) |
| `\S` | `[^ \t\r\n\f\v]` | Any non-whitespace |
| `.` | *(special)* | Any single character **except** newline (by default) |

```php
preg_match('/\d/', 'Order 123', $matches);
echo $matches[0], PHP_EOL;    // 1
preg_match('/\w+/', 'hello_world', $matches);
echo $matches[0], PHP_EOL;    // hello_world
preg_match('/\s/', "hello world", $matches);
var_dump($matches[0]);        // string(1) " "
preg_match('/./', 'abc', $matches);
echo $matches[0], PHP_EOL;    // a
```
{: data-run="" }

Note: `.` is not a <q>character class</q> in the `[...]` sense, but it's related — it matches broadly. We'll keep using it as we go.

The `+` in `\w+` means <q>one or more of the preceding</q> — a **quantifier**, which [chapter 4](04-quantifiers.md) covers properly.

---

## 6) Unicode Character Properties (a bit more)

If you need to match letters from other languages, digits from other scripts, or emoji, you can use Unicode properties with the `u` [flag](01-basics.md#5-case-and-flags).

```php
preg_match('/^\p{L}+$/u', 'café', $matches); // letters
echo $matches[0], PHP_EOL;                   // café
preg_match('/^\p{N}+$/u', '١٢٣', $matches);  // Arabic-Indic digits
echo $matches[0], PHP_EOL;                   // ١٢٣
```
{: data-run="" }

The `^` and `$` around the patterns are [anchors](03-anchors-boundaries.md): read `/^\p{L}+$/u` as <q>only letters from start to end</q>. They get their own chapter next, with the one exception: `$` also accepts a final newline, which `\z` does not.

The `\p{Emoji}` property needs a newer engine (PCRE2 10.40, so PHP 8.2 and newer):

```php
preg_match('/\p{Emoji}/u', 'Hi 👋', $matches); // matches emoji — PHP 8.2+
```

Whether a property is accepted depends on the PCRE2 version bundled with your PHP build: `\p{Emoji}` needs PCRE2 10.40 or newer (PHP 8.2 and newer bundle it), and an older PHP refuses the pattern outright with a compilation error instead of matching.

Common ones:

| Property | Meaning |
|----------|---------|
| `\p{L}` | Any letter (from any language) |
| `\p{N}` | Any number |
| `\p{P}` | Punctuation |
| `\p{S}` | Symbols |
| `\p{Z}` | Separators (spaces) |
| `\p{C}` | Other/control characters |

**Important:** For `\p{...}` and `\P{...}` you almost always need the `u` flag.

If you don't need Unicode right now, it's perfectly fine to skip this section and come back to it later.

---

## 7) Putting It Together

Character classes shine when combined with other concepts you'll learn soon:

- **[Anchors](03-anchors-boundaries.md)** (`^`, `$`) to match the whole string: `/^[0-9]+$/` means <q>only digits</q>
- **[Quantifiers](04-quantifiers.md)** (`+`, `*`, `{n,m}`) to say <q>one or more</q>, <q>zero or more</q>, etc.

For example, to check if something is all digits: `/^[0-9]+$/` — but don't worry, we'll explain `^`, `$` and `+` properly in the next chapters.

---

## 8) Exercises

Only use what you've learned in this chapter and [chapter 1](01-basics.md).

### Exercise 1: Vowels
Write a pattern that matches any vowel (`a`, `e`, `i`, `o`, `u`) in lowercase.

<details markdown="1">
<summary>Solution</summary>

```php
'/[aeiou]/'
```

</details>

### Exercise 2: Digits with shorthand
Write a pattern using `\d` that matches a single digit.

<details markdown="1">
<summary>Solution</summary>

```php
'/\d/'
```

</details>

### Exercise 3: Not a letter
Write a pattern that matches any character that is **not** a letter (A-Z, a-z).

<details markdown="1">
<summary>Solution</summary>

```php
'/[^A-Za-z]/'
```

</details>

### Exercise 4: Literal dot in a class
Write a pattern using a character class to match a literal dot.

<details markdown="1">
<summary>Solution</summary>

```php
'/[.]/'
```

</details>

### Exercise 5: Word characters
Write a pattern that matches one or more word characters (`\w+`). Test it mentally on `"hello_123"`.

<details markdown="1">
<summary>Solution</summary>

```php
'/\w+/'
```

</details>

---

## Key Takeaways

- **Character classes** `[...]` match **one** character from a set.
- **Ranges** like `[0-9]`, `[a-z]` cover consecutive characters.
- **Negation** `[^...]` matches one character **not** in the set.
- **Shorthands** `\d`, `\D`, `\w`, `\W`, `\s`, `\S` cover common cases.
- Inside `[...]`, `.` is literal. Watch out for `]`, `\`, `-` and `^`.
- For Unicode properties use `\p{...}` with the `u` flag.
- `[A-z]` is a common trap — be explicit with `[A-Za-z]` if you only want letters.

---

## Common Pitfalls

- **`[A-z]` is wrong for <q>all letters</q>** — it includes characters between `Z` and `a` in ASCII (`[`, `\`, `]`, `^`, `_`, `` ` ``).
- **Forgetting `u` for `\p{}`** — without `u`, Unicode properties often won't behave as expected.
- **Confusing `.` and `[.]`** — outside classes `.` is <q>any character</q>, inside `[.]` it's a literal dot.

---

## Optional: Tools to Inspect Patterns

If you'd like to visualize or explain a character class, you can use these optional tools. Not required to learn the concepts.

```bash
vendor/bin/regex explain '/[aeiou]/'
vendor/bin/regex diagram '/\d+/'
```

```php
use PHPRegex\Toolkit\Regex;

$regex = Regex::create();
echo $regex->explain('/[^0-9]/'), PHP_EOL;
// Regex matches
//   Character Class: any character except [ Range: from '0' to '9' ]
```
{: data-run="library" }

---

**Next:** [Chapter 3: Anchors & Boundaries](03-anchors-boundaries.md)
