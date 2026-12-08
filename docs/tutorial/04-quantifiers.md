---
layout: tutorial
description: "Control repetition with *, +, ?, and {n,m} — and understand greedy vs lazy matching."
head_title: "Quantifiers, greediness and laziness in PHP regex"
---

# Chapter 4: Quantifiers & Greediness

> **Goal:** Say *how many times* something should match.

---

## 1) What are Quantifiers?

A **quantifier** applies to the element right before it. It tells the engine: <q>match this thing this many times</q>.

We've already seen them in passing, now we'll look at them properly.

| Quantifier | Meaning | Example |
|------------|---------|---------|
| `*` | Zero or more | `a*` matches "", "a", "aa", ... |
| `+` | One or more | `a+` matches "a", "aa", ... (at least one) |
| `?` | Zero or one | `a?` matches "" or "a" (optional) |
| `{n}` | Exactly `n` | `a{3}` matches "aaa" |
| `{n,}` | At least `n` | `a{2,}` matches "aa", "aaa", ... |
| `{n,m}` | Between `n` and `m` | `a{2,4}` matches "aa", "aaa", "aaaa" |

They work on a single character, a [character class](02-character-classes.md), or a [group](05-groups-alternation.md) (we'll see groups next chapter).

---

## 2) The Basics

### `*` — zero or more

```php
preg_match('/ab*/', 'a', $matches);    // zero 'b's
echo $matches[0], PHP_EOL;             // a
preg_match('/ab*/', 'ab', $matches);
echo $matches[0], PHP_EOL;             // ab
preg_match('/ab*/', 'abbb', $matches);
echo $matches[0], PHP_EOL;             // abbb
```
{: data-run="" }

### `+` — one or more

```php
// no match: + needs at least one 'b'
echo preg_match('/ab+/', 'a'), PHP_EOL; // 0
preg_match('/ab+/', 'ab', $matches);
echo $matches[0], PHP_EOL;              // ab
preg_match('/ab+/', 'abbb', $matches);
echo $matches[0], PHP_EOL;              // abbb
```
{: data-run="" }

### `?` — zero or one (optional)

```php
preg_match('/ab?/', 'a', $matches);
echo $matches[0], PHP_EOL;            // a
preg_match('/ab?/', 'ab', $matches);
echo $matches[0], PHP_EOL;            // ab
preg_match('/ab?/', 'abb', $matches); // only takes one 'b'
echo $matches[0], PHP_EOL;            // ab
```
{: data-run="" }

### Combining with character classes

This is where quantifiers become really useful.

```php
preg_match('/\d+/', 'Order 123', $matches);
echo $matches[0], PHP_EOL;                       // 123
preg_match('/[a-z]+/', 'Hello World', $matches);
echo $matches[0], PHP_EOL;                       // ello
preg_match('/\s*/', 'abc', $matches);            // zero spaces: an empty match
echo '[' . $matches[0] . ']', PHP_EOL;           // []
```
{: data-run="" }

---

## 3) Exact Ranges with `{}`

When you need precision, use curly braces.

```php
preg_match('/\d{3}/', '123', $matches);
echo $matches[0], PHP_EOL;                  // 123
echo preg_match('/\d{3}/', '12'), PHP_EOL;  // 0
preg_match('/\d{3}/', '12345', $matches);   // the first 3
echo $matches[0], PHP_EOL;                  // 123
preg_match('/\d{2,4}/', '12345', $matches); // up to 4
echo $matches[0], PHP_EOL;                  // 1234
// no match: {2,} needs at least 2
echo preg_match('/\d{2,}/', '1'), PHP_EOL;  // 0
preg_match('/\d{2,}/', '123', $matches);
echo $matches[0], PHP_EOL;                  // 123
```
{: data-run="" }

A common example: a 3-digit code: `/^\d{3}$/` with [anchors](03-anchors-boundaries.md) to match the whole string.

---

## 4) Greedy by Default

By default, quantifiers are **greedy**. That means: <q>take as much as possible while still allowing the rest of the pattern to match</q>.

```php
$text = "<p>hello</p>";

preg_match('/<.+>/', $text, $matches);
echo $matches[0], PHP_EOL; // <p>hello</p>
```
{: data-run="" }

The `.+` could stop earlier, but greedy makes it go all the way to the last `>`.

### How does it actually work?

The engine tries to match greedily first. If later parts of the pattern fail, it **backtracks**: it gives back one character at a time and tries again.

This is normal behaviour. Backtracking only becomes problematic in very specific cases with nested quantifiers — we'll touch on that briefly at the end and go deeper in [Chapter 8](08-performance-redos.md).

---

## 5) Lazy (Non-Greedy) Matching

To make a quantifier **lazy**, add `?` after it: `*?`, `+?`, `??`, `{n,m}?`

A lazy quantifier does the opposite: <q>take as little as possible</q>.

```php
$text = "<p>hello</p>";

preg_match('/<.+?>/', $text, $matches);
echo $matches[0], PHP_EOL; // <p>
```
{: data-run="" }

### Greedy vs Lazy side by side

```php
$text = "<div>test</div>";

preg_match('/<.+>/',  $text, $m1);  // greedy
preg_match('/<.+?>/', $text, $m2);  // lazy

echo $m1[0], PHP_EOL; // <div>test</div>
echo $m2[0], PHP_EOL; // <div>
```
{: data-run="" }

### Extracting content between tags

To get just the inside of the first tag, lazy is perfect:

```php
$text = "<p>hello</p><p>world</p>";

preg_match('/<p>(.+?)<\/p>/', $text, $matches);
echo $matches[1], PHP_EOL; // hello
```
{: data-run="" }

`$matches[1]` holds what the pair of plain parentheses `(.+?)` captured — a **capturing group**, which [chapter 5](05-groups-alternation.md) introduces properly.

If you want **all** matches, use `preg_match_all()`.

```php
$text = "<p>hello</p><p>world</p>";

preg_match_all('/<p>(.+?)<\/p>/', $text, $matches);
echo json_encode($matches[1]), PHP_EOL; // ["hello","world"]
```
{: data-run="" }

---

## 6) A Note on Possessive Quantifiers

You might see `++`, `*+`, `?+`. These are **possessive** quantifiers: they never give back characters if something goes wrong. They can help in specific performance cases, but they're not something you need to reach for on day one.

For now, just know they exist. We'll cover when they matter in [Chapter 8: Performance & ReDoS](08-performance-redos.md).

---

## 7) Exercises

Use only what you've learned so far ([Chapters 1-3](01-basics.md)).

### Exercise 1: Zero or more
Write a pattern that matches `go`, `goo`, `gooo`, etc. using `*`.

<details markdown="1">
<summary>Solution</summary>

```php
'/go*/'
```

</details>

### Exercise 2: One or more
Write a pattern using `\d+` that matches one or more digits.

<details markdown="1">
<summary>Solution</summary>

```php
'/\d+/'
```

</details>

### Exercise 3: Optional letter
Write a pattern that matches `color` or `colour` (the `u` is optional).

<details markdown="1">
<summary>Solution</summary>

```php
'/colou?r/'
```

</details>

### Exercise 4: Exact count
Write a pattern that matches exactly 4 digits.

<details markdown="1">
<summary>Solution</summary>

```php
'/\d{4}/'
```

</details>

### Exercise 5: Greedy vs lazy
Given `<b>bold</b>`, write two patterns:
1. A greedy one that matches the whole thing
2. A lazy one that matches only `<b>`

<details markdown="1">
<summary>Solution</summary>

```php
// 1) Greedy
'/<.+>/' 

// 2) Lazy
'/<.+?>/'
```

</details>

---

## Key Takeaways

- **Quantifiers** control how many times to repeat: `*`, `+`, `?`, `{n,m}`
- `*` = 0 or more, `+` = 1 or more, `?` = 0 or 1
- Use `{n}`, `{n,}`, `{n,m}` for precise counts
- **Greedy** (default) = match as much as possible
- **Lazy** (`?` after quantifier) = match as little as possible
- Mix with [character classes](02-character-classes.md) and [anchors](03-anchors-boundaries.md) for powerful patterns

---

## Common Pitfalls

- **Forgetting `+` needs at least one** — `/\d+/` won't match an empty string
- **Greedy going too far** — use lazy `+?`/`*?` when you want the *first* match between delimiters
- **Not anchoring when validating** — `/\d+/` finds digits anywhere. If you want *only* digits, use `/^\d+$/`

---

## Optional: Tools to Inspect Patterns

If you'd like to visualize greedy vs lazy behavior, these tools are optional:

```bash
vendor/bin/regex explain '/<.+?>/'
vendor/bin/regex diagram '/\d{2,4}/'
```

```php
use PHPRegex\Toolkit\Regex;

$regex = Regex::create();
echo $regex->explain('/a+?/'), PHP_EOL;
// Regex matches
//   'a', one or more times (as few as possible)
```
{: data-run="library" }

---

**Next:** [Chapter 5: Groups & Alternation](05-groups-alternation.md)
