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

namespace PHPRegex\Tests\Integration\Bridge\Symfony;

use PHPRegex\Symfony\Command\SecurityCommand;
use PHPRegex\Symfony\Security\SecurityAccessControlAnalyzer;
use PHPRegex\Symfony\Security\SecurityConfigExtractor;
use PHPRegex\Symfony\Security\SecurityFirewallAnalyzer;
use PHPRegex\Tests\Support\TemporaryProject;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * What regex:security prints, from a configuration file, of the rules it
 * could not compare, of a rule that never applies and of hosts it could not
 * read.
 */
final class SecurityCommandUnreadRulesTest extends TestCase
{
    use TemporaryProject;

    /**
     * "/a/a" is public, and the ROLE_ADMIN rule never sees it. The path of
     * the first rule holds a backreference, which the solver compares with
     * no other path: the command names the two rules, without -v, and does
     * not say that no rule conflicts with another. Nothing is found, so the
     * exit code stays 0, as with a rule left out.
     */
    #[Test]
    public function test_command_names_the_rules_it_could_not_compare(): void
    {
        $this->assertSame([1, 1], [preg_match('{^/(a|b)/\1}', '/a/a'), preg_match('{^/a/a}', '/a/a')]);

        $path = $this->makeProject([
            'security.yaml' => "security:\n    access_control:\n        - { path: '^/(a|b)/\\1', roles: PUBLIC_ACCESS }\n        - { path: '^/a/a', roles: ROLE_ADMIN }\n",
        ]).'/security.yaml';

        $tester = new CommandTester(self::command());
        $status = $tester->execute(['--config' => [$path], '--skip-firewalls' => true], ['verbosity' => OutputInterface::VERBOSITY_NORMAL]);
        $display = $tester->getDisplay();

        $this->assertSame(Command::SUCCESS, $status, $display);
        $this->assertMatchesRegularExpression('/WARN\s+1 pairs of access_control rules could not be compared: #1 \(.*security\.yaml:3\) with #2 \(.*security\.yaml:4\)\./', $display);
        $this->assertMatchesRegularExpression('/WARN\s+No access_control conflicts detected, but not every rule could be compared\./', $display);
        $this->assertStringNotContainsString('PASS', $display);
        $this->assertStringNotContainsString('Skipped pair', $display);

        $tester->execute(['--config' => [$path], '--skip-firewalls' => true], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]);
        $this->assertMatchesRegularExpression('/Skipped pair #1 \(.*security\.yaml:3\) with #2 \(.*security\.yaml:4\)\s*:\s*Backreferences, /', $tester->getDisplay());
    }

    /**
     * No path holds a space before its start: the rule never applies,
     * whatever the release of symfony/http-foundation, and the exit code is
     * the one of a shadowed rule.
     */
    #[Test]
    public function test_command_fails_on_a_rule_whose_path_no_request_matches(): void
    {
        $this->assertSame([0, 1], [preg_match('{ ^/admin}', '/admin'), preg_match('{^/admin}', '/admin')]);

        $path = $this->makeProject([
            'security.yaml' => "security:\n    access_control:\n        - { path: ' ^/admin', roles: ROLE_ADMIN }\n",
        ]).'/security.yaml';

        $tester = new CommandTester(self::command());
        $status = $tester->execute(['--config' => [$path], '--skip-firewalls' => true]);
        $display = $tester->getDisplay();

        $this->assertSame(Command::FAILURE, $status, $display);
        $this->assertMatchesRegularExpression('/FAIL\s+1 rules match no path\./', $display);
        $this->assertMatchesRegularExpression('/FAIL\s+#1 \(.*security\.yaml:3\) matches no path/', $display);
        $this->assertStringContainsString('the rule never applies.', $display);
        $this->assertStringNotContainsString('PASS', $display);
    }

    /**
     * The two hosts share "xx.example.com" and neither holds the other. The
     * solver gives up on both: the paths decide, and the finding says that
     * the hosts were not read.
     */
    #[Test]
    public function test_command_notes_the_hosts_it_could_not_evaluate(): void
    {
        $hosts = ['^(?:a|(x)\1)\.example\.com$', '^(?:b|(x)\1)\.example\.com$'];
        foreach ([['a', 1, 0], ['b', 0, 1], ['xx', 1, 1]] as [$name, $public, $admin]) {
            $this->assertSame([$public, $admin], [preg_match('{'.$hosts[0].'}i', $name.'.example.com'), preg_match('{'.$hosts[1].'}i', $name.'.example.com')], $name);
        }

        $path = $this->makeProject([
            'security.yaml' => "security:\n    access_control:\n        - { path: ^/admin, host: '".$hosts[0]."', roles: PUBLIC_ACCESS }\n        - { path: ^/admin, host: '".$hosts[1]."', roles: ROLE_ADMIN }\n",
        ]).'/security.yaml';

        $tester = new CommandTester(self::command());
        $status = $tester->execute(['--config' => [$path], '--skip-firewalls' => true]);
        $display = $tester->getDisplay();

        $this->assertSame(Command::FAILURE, $status, $display);
        $this->assertStringContainsString('1 critical shadowing conflicts detected.', $display);
        $this->assertStringContainsString('Note: Host restrictions are not evaluated.', $display);
        $this->assertStringContainsString('2 rules use host restrictions that could not be analyzed.', $display);
    }

    private static function command(): SecurityCommand
    {
        return new SecurityCommand(
            new SecurityConfigExtractor(),
            new SecurityAccessControlAnalyzer(Regex::create()),
            new SecurityFirewallAnalyzer(Regex::create()),
        );
    }
}
