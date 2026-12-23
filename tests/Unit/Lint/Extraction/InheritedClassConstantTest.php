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

namespace PHPRegex\Tests\Unit\Lint\Extraction;

use PHPRegex\Tests\Support\ExtractsAcrossFiles;
use PHPRegex\Tests\Support\PcreGates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A class reads the constants it inherits: self::, static:: of a final
 * class, the name of the class and parent:: go up the classes it extends
 * to the first that declares the name, in the file or in another file of
 * the project. A constant of a parent is the parent's: the self:: written
 * in its value names the parent.
 *
 * The climb stops, and nothing is read, at a class that declares the name
 * with a value its file does not prove, at a private constant, which PHP
 * does not pass on, and at a class that implements an interface or uses a
 * trait, either of which may give the name too.
 *
 * PHP runs each file, its preg_match() printing the pattern it is given:
 * what it prints is what is read, or the row says why it is not.
 */
final class InheritedClassConstantTest extends TestCase
{
    use ExtractsAcrossFiles;
    use PcreGates;

    /**
     * @return iterable<string, array{code: string, read: list<string>, given: list<string>}>
     */
    public static function provideInheritedConstants(): iterable
    {
        $parent = "class Base\n{\n    const RE = '/base/';\n    const PART = 'base';\n    const BUILT = '/' . self::PART . '/';\n    protected const SHIELDED = '/shielded/';\n}\n\n";

        yield 'self:: of a constant the parent declares' => [
            'code' => $parent."class Child extends Base\n{\n    public function run(string \$s): int\n    {\n        return preg_match(self::RE, \$s);\n    }\n}\n\n(new Child())->run('x');\n",
            'read' => ['/base/'],
            'given' => ['/base/'],
        ];
        yield 'parent:: of a constant the class declares again' => [
            'code' => $parent."class Child extends Base\n{\n    const RE = '/child/';\n\n    public function run(string \$s): int\n    {\n        return preg_match(parent::RE, \$s);\n    }\n}\n\n(new Child())->run('x');\n",
            'read' => ['/base/'],
            'given' => ['/base/'],
        ];
        yield 'self:: of a constant the class declares again' => [
            'code' => $parent."class Child extends Base\n{\n    const RE = '/child/';\n\n    public function run(string \$s): int\n    {\n        return preg_match(self::RE, \$s);\n    }\n}\n\n(new Child())->run('x');\n",
            'read' => ['/child/'],
            'given' => ['/child/'],
        ];
        yield 'static:: in a final class' => [
            'code' => $parent."final class Child extends Base\n{\n    public function run(string \$s): int\n    {\n        return preg_match(static::RE, \$s);\n    }\n}\n\n(new Child())->run('x');\n",
            'read' => ['/base/'],
            'given' => ['/base/'],
        ];
        yield 'the name of a class that inherits it' => [
            'code' => $parent."class Child extends Base\n{\n}\n\npreg_match(Child::RE, 'x');\n",
            'read' => ['/base/'],
            'given' => ['/base/'],
        ];
        yield 'self:: in the value of the parent names the parent' => [
            'code' => $parent."final class Child extends Base\n{\n    const PART = 'child';\n\n    public function run(string \$s): int\n    {\n        return preg_match(self::BUILT, \$s);\n    }\n}\n\n(new Child())->run('x');\n",
            'read' => ['/base/'],
            'given' => ['/base/'],
        ];
        yield 'a constant of a grandparent' => [
            'code' => $parent."class Middle extends Base\n{\n}\n\nfinal class Child extends Middle\n{\n    public function run(string \$s): int\n    {\n        return preg_match(self::RE, \$s) + preg_match(parent::RE, \$s);\n    }\n}\n\n(new Child())->run('x');\n",
            'read' => ['/base/'],
            'given' => ['/base/', '/base/'],
        ];
        yield 'a protected constant' => [
            'code' => $parent."class Child extends Base\n{\n    public function run(string \$s): int\n    {\n        return preg_match(self::SHIELDED, \$s);\n    }\n}\n\n(new Child())->run('x');\n",
            'read' => ['/shielded/'],
            'given' => ['/shielded/'],
        ];
        // static:: names the class the method is called on, and a class
        // that extends Child may declare its own RE.
        yield 'static:: in a class that may be extended' => [
            'code' => $parent."class Child extends Base\n{\n    public function run(string \$s): int\n    {\n        return preg_match(static::RE, \$s);\n    }\n}\n\n(new Child())->run('x');\n",
            'read' => [],
            'given' => ['/base/'],
        ];
        // The parent declares the name: what its file does not prove is
        // not passed over for the constant of the class it extends.
        yield 'a parent declaring it with a value the file does not prove' => [
            'code' => $parent."class Middle extends Base\n{\n    const RE = BASE_PATTERN;\n}\n\nfinal class Child extends Middle\n{\n    public function run(string \$s): int\n    {\n        return preg_match(self::RE, \$s);\n    }\n}\n\n(new Child())->run('x');\n",
            'read' => [],
            'given' => ['/middle/'],
        ];
        // A class that implements an interface or uses a trait may take
        // the name from it; both giving it with the parent is an error.
        yield 'a class implementing an interface' => [
            'code' => $parent."interface Marker\n{\n}\n\nfinal class Child extends Base implements Marker\n{\n    public function run(string \$s): int\n    {\n        return preg_match(self::RE, \$s);\n    }\n}\n\n(new Child())->run('x');\n",
            'read' => [],
            'given' => ['/base/'],
        ];
        yield 'a class using a trait' => [
            'code' => $parent."trait Helps\n{\n}\n\nfinal class Child extends Base\n{\n    use Helps;\n\n    public function run(string \$s): int\n    {\n        return preg_match(self::RE, \$s);\n    }\n}\n\n(new Child())->run('x');\n",
            'read' => [],
            'given' => ['/base/'],
        ];
        yield 'a parent implementing an interface' => [
            'code' => "interface Marker\n{\n}\n\nclass Base implements Marker\n{\n    const RE = '/base/';\n}\n\nclass Middle extends Base\n{\n}\n\nfinal class Child extends Middle\n{\n    public function run(string \$s): int\n    {\n        return preg_match(self::RE, \$s);\n    }\n}\n\n(new Child())->run('x');\n",
            'read' => ['/base/'],
            'given' => ['/base/'],
        ];
        // Declared in two branches, the parent is not known.
        yield 'a parent declared twice in the file' => [
            'code' => "if (PHP_INT_SIZE > 4) {\n    class Base\n    {\n        const RE = '/wide/';\n    }\n} else {\n    class Base\n    {\n        const RE = '/narrow/';\n    }\n}\n\nfinal class Child extends Base\n{\n    public function run(string \$s): int\n    {\n        return preg_match(self::RE, \$s);\n    }\n}\n\n(new Child())->run('x');\n",
            'read' => [],
            'given' => ['/wide/'],
        ];
        yield 'a class whose parent is not declared' => [
            'code' => "final class Child extends \\ArrayObject\n{\n    public function run(string \$s): int\n    {\n        return preg_match('/' . self::ARRAY_AS_PROPS . '/', \$s);\n    }\n}\n\n(new Child())->run('x');\n",
            'read' => [],
            'given' => ['/2/'],
        ];
    }

    /**
     * @param list<string> $read  the patterns read, sorted
     * @param list<string> $given the patterns PHP gives the calls, sorted
     */
    #[Test]
    #[DataProvider('provideInheritedConstants')]
    public function test_a_class_reads_the_constant_it_inherits(string $code, array $read, array $given): void
    {
        $this->assertSame($given, self::givenByPhp([$code]), 'PHP gives the calls these patterns.');
        $this->assertSame([], array_values(array_diff($read, $given)), 'Nothing is read that PHP does not give.');
        // A literal two calls read is reported once, at the literal.

        $patterns = $this->patternsReadByBoth("<?php\n\n".$code);
        sort($patterns, \SORT_STRING);
        $this->assertSame($read, $patterns);
    }

    /**
     * A private constant is not passed on: PHP stops on the read, and
     * nothing is read.
     */
    #[Test]
    public function test_a_private_constant_of_the_parent_is_not_read(): void
    {
        $code = "class Base\n{\n    private const RE = '/base/';\n}\n\nfinal class Child extends Base\n{\n    public function run(string \$s): int\n    {\n        return preg_match(self::RE, \$s) + preg_match(parent::RE, \$s);\n    }\n}\n\ntry {\n    (new Child())->run('x');\n} catch (\\Error \$e) {\n    echo \$e->getMessage(), \"\\n\";\n}\n";

        $this->assertSame(['Undefined constant Oracle\\Child::RE'], self::givenByPhp([$code]));
        $this->assertSame([], $this->patternsReadByBoth("<?php\n\n".$code));
    }

    /**
     * Classes that extend each other: PHP declares neither, and nothing
     * is read; the climb ends.
     */
    #[Test]
    public function test_classes_extending_each_other_read_nothing(): void
    {
        $code = "class First extends Second\n{\n    const OTHER = '/other/';\n\n    public function run(string \$s): int\n    {\n        return preg_match(self::RE, \$s);\n    }\n}\n\nclass Second extends First\n{\n}\n";

        $process = \proc_open([\PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'display_errors=stderr', '-r', "namespace Oracle;\n".$code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        \stream_get_contents($pipes[1]);
        $this->assertStringContainsString('Class "Oracle\\Second" not found', (string) \stream_get_contents($pipes[2]));
        $this->assertNotSame(0, \proc_close($process));

        $this->assertSame([], $this->patternsReadByBoth("<?php\n\n".$code));
    }

    /**
     * The parent declared in another file of the project, or in a
     * library: the climb goes on there, by the same rules.
     *
     * @return iterable<string, array{parents: string, library: bool, read: list<string>, given: list<string>}>
     */
    public static function provideParentsOfAnotherFile(): iterable
    {
        $base = "class Base\n{\n    const RE = '/base/';\n}\n";

        yield 'a parent of the project' => [
            'parents' => $base,
            'library' => false,
            'read' => ['/base/'],
            'given' => ['/base/', '/base/'],
        ];
        yield 'a parent of a library' => [
            'parents' => $base,
            'library' => true,
            'read' => ['/base/'],
            'given' => ['/base/', '/base/'],
        ];
        yield 'a grandparent through a parent of the project' => [
            'parents' => "class Root\n{\n    const RE = '/base/';\n}\n\nclass Base extends Root\n{\n    const OTHER = '/other/';\n}\n",
            'library' => false,
            'read' => ['/base/'],
            'given' => ['/base/', '/base/'],
        ];
        yield 'a parent declaring it with a value its file does not prove' => [
            'parents' => "class Root\n{\n    const RE = '/root/';\n}\n\nclass Base extends Root\n{\n    const RE = ['/base/'][0];\n}\n",
            'library' => false,
            'read' => [],
            'given' => ['/base/', '/base/'],
        ];
        yield 'a parent of a library with a private constant' => [
            'parents' => "class Base\n{\n    private const RE = '/base/';\n    const KEPT = '/kept/';\n}\n",
            'library' => true,
            'read' => [],
            'given' => [],
        ];
        yield 'a parent with a private constant' => [
            'parents' => "class Root\n{\n    const OTHER = '/other/';\n}\n\nclass Base extends Root\n{\n    private const RE = '/base/';\n    const KEPT = '/kept/';\n}\n",
            'library' => false,
            'read' => [],
            'given' => [],
        ];
        yield 'a parent implementing an interface' => [
            'parents' => "interface Marker\n{\n}\n\nclass Base implements Marker\n{\n    const OTHER = '/other/';\n}\n",
            'library' => false,
            'read' => [],
            'given' => [],
        ];
        yield 'a parent using a trait' => [
            'parents' => "trait Helps\n{\n    const RE = '/trait/';\n}\n\nclass Base\n{\n    use Helps;\n\n    const OTHER = '/other/';\n}\n",
            'library' => false,
            'read' => [],
            'given' => ['/trait/', '/trait/'],
        ];
    }

    /**
     * @param list<string> $read  the patterns read, sorted
     * @param list<string> $given the patterns PHP gives the calls, sorted
     */
    #[Test]
    #[DataProvider('provideParentsOfAnotherFile')]
    public function test_a_class_reads_the_constant_a_parent_of_another_file_declares(string $parents, bool $library, array $read, array $given): void
    {
        if (1 === preg_match('/^trait \w+\s*+\{\s*+const /m', $parents)) {
            $this->requiresPhp('8.2', 'A constant declared by a trait', 'refuses one');
        }

        $child = "final class Child extends Base\n{\n    public function run(string \$s): int\n    {\n        return preg_match(self::RE, \$s) + preg_match(parent::RE, \$s);\n    }\n}\n";
        $run = "try {\n    (new Child())->run('x');\n} catch (\\Error \$e) {\n}\n";

        $this->assertSame($given, self::givenByPhp([$parents, $child, $run]), 'PHP gives the calls these patterns.');
        $this->assertSame([], array_values(array_diff($read, $given)), 'Nothing is read that PHP does not give.');

        $files = ['Child.php' => "<?php\n\n".$child];
        $declared = ['Base.php' => "<?php\n\n".$parents];
        $this->assertSame($read, $library ? $this->patternsAcross($files, $declared) : $this->patternsAcross($files + $declared));
    }

    /**
     * Each read of a constant a parent of another file declares ends
     * constant, but static:: of a constant that is not final in a class
     * that may be extended: a class extending Child may declare its own.
     */
    #[Test]
    public function test_each_read_of_an_inherited_constant_ends_in_its_state(): void
    {
        $parents = "class Base\n{\n    const OPEN = '/open/';\n    final const FIXED = '/fixed/';\n}\n";
        $child = "class Child extends Base\n{\n    public function run(string \$s): int\n    {\n        return preg_match(self::OPEN, \$s) + preg_match(parent::OPEN, \$s) + preg_match(static::FIXED, \$s)\n            + preg_match(Child::OPEN, \$s) + preg_match(static::OPEN, \$s);\n    }\n}\n";

        $this->assertSame(['/fixed/', '/open/', '/open/', '/open/', '/open/'], self::givenByPhp([$parents, $child, "(new Child())->run('x');\n"]));
        $this->assertSame([
            ['file' => 'Child.php', 'expression' => 'self::OPEN', 'state' => 'constant'],
            ['file' => 'Child.php', 'expression' => 'parent::OPEN', 'state' => 'constant'],
            ['file' => 'Child.php', 'expression' => 'static::FIXED', 'state' => 'constant'],
            ['file' => 'Child.php', 'expression' => 'Child::OPEN', 'state' => 'constant'],
            ['file' => 'Child.php', 'expression' => 'static::OPEN', 'state' => 'opaque'],
        ], $this->argumentsAcross(['Child.php' => "<?php\n\n".$child, 'Base.php' => "<?php\n\n".$parents]));
    }

    /**
     * The patterns PHP gives preg_match() running the pieces of code one
     * after the other, with a function of the namespace standing for it,
     * sorted; what a caught error says is printed too.
     *
     * @param list<string> $pieces
     *
     * @return list<string>
     */
    private static function givenByPhp(array $pieces): array
    {
        $printer = "function preg_match(string \$pattern, string \$subject): int { echo \$pattern, \"\\n\"; return 0; }\n";
        $oracle = "namespace Oracle;\n\nconst BASE_PATTERN = '/middle/';\n\n".$printer.implode("\n", $pieces);
        $process = \proc_open([\PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'display_errors=stderr', '-r', $oracle], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $out = (string) \stream_get_contents($pipes[1]);
        $err = (string) \stream_get_contents($pipes[2]);
        self::assertSame(0, \proc_close($process), $err);

        $given = array_values(array_filter(explode("\n", $out), static fn (string $line): bool => '' !== $line));
        sort($given, \SORT_STRING);

        return $given;
    }
}
