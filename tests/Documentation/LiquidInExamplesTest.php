<?php

declare(strict_types=1);

/*
 * This file is part of the PHPRegex package.
 *
 * (c) Younes ENNAJI <younes.ennaji.pro@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace PHPRegex\Tests\Documentation;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The site reads a page with Liquid before Markdown: a "{{" or a "{%" of an
 * example is its own there, inside a code span or a fence too. The workflow
 * `if: ${{ !cancelled() }}` was published as `if: $`, and `a{{2}}` as `a2`.
 * Braces an example shows stand between {% raw %} and {% endraw %}; those of
 * the site's own data, as its version, are left to Liquid.
 */
#[Group('documentation')]
final class LiquidInExamplesTest extends TestCase
{
    private const DOCS = __DIR__.'/../../docs';

    /**
     * A fence, or a code span on one paragraph.
     */
    private const CODE = '/^(```+|~~~+)[^\n]*\n.*?^\1|(?<!`)(`+)(?!`)(?:(?!\n\n).)*?(?<!`)\2(?!`)/ms';

    /**
     * What Liquid is meant to read in an example: the site's data. The page
     * of the sponsors lists them with loops of its own.
     */
    private const TEMPLATE = '/\{\{ site\.data\.[\w.]+ \}\}/';

    private const TEMPLATED_PAGES = ['sponsorship.md'];

    #[Test]
    public function test_the_braces_of_an_example_are_kept_from_liquid(): void
    {
        $this->assertSame(['3: `a{{2}}`', '5: if: ${{ !cancelled() }}'], self::bracesLeftToLiquid("{% raw %}`{{ a }}`{% endraw %}\n\n`a{{2}}`\n```yaml\nif: \${{ !cancelled() }}\nv: {{ site.data.product.version }}\n```\n{% if page.x %}{% endif %}\n"));

        $found = [];
        $pages = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator(self::DOCS, \FilesystemIterator::SKIP_DOTS),
            static fn (\SplFileInfo $file): bool => !\in_array($file->getFilename(), ['_site', 'vendor', 'node_modules', '.jekyll-cache'], true),
        )) as $file) {
            $this->assertInstanceOf(\SplFileInfo::class, $file);
            if ('md' !== $file->getExtension() || \in_array($file->getFilename(), self::TEMPLATED_PAGES, true)) {
                continue;
            }

            $pages++;
            foreach (self::bracesLeftToLiquid((string) file_get_contents($file->getPathname())) as $line) {
                $found[] = substr($file->getPathname(), \strlen(self::DOCS) + 1).':'.$line;
            }
        }

        $this->assertGreaterThan(100, $pages);
        $this->assertSame([], $found, 'Wrap the example in {% raw %} and {% endraw %}.');
    }

    /**
     * @return list<string> the line of each, with what it holds
     */
    private static function bracesLeftToLiquid(string $page): array
    {
        $blank = static fn (array $match): string => (string) preg_replace('/[^\n]/', ' ', $match[0]);
        $page = (string) preg_replace_callback('/\{%-?\s*raw\s*-?%\}.*?\{%-?\s*endraw\s*-?%\}/s', $blank, $page);
        $page = (string) preg_replace_callback(self::TEMPLATE, $blank, $page);
        preg_match_all(self::CODE, $page, $examples, \PREG_OFFSET_CAPTURE);

        $lines = [];
        foreach ($examples[0] as [$example, $offset]) {
            foreach (explode("\n", $example) as $at => $line) {
                if (str_contains($line, '{{') || str_contains($line, '{%')) {
                    $lines[] = \sprintf('%d: %s', substr_count($page, "\n", 0, $offset) + $at + 1, trim($line));
                }
            }
        }

        return $lines;
    }
}
