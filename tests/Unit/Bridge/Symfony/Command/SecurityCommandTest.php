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

namespace PHPRegex\Tests\Unit\Bridge\Symfony\Command;

use PHPRegex\Symfony\Command\SecurityCommand;
use PHPRegex\Symfony\Security\SecurityAccessControlAnalyzer;
use PHPRegex\Symfony\Security\SecurityAccessSuggestionBuilder;
use PHPRegex\Symfony\Security\SecurityConfigExtractor;
use PHPRegex\Symfony\Security\SecurityConfigLocator;
use PHPRegex\Symfony\Security\SecurityFirewallAnalyzer;
use PHPRegex\Tests\Support\EngineProbe;
use PHPRegex\Tests\Support\SecurityConfigFunctionOverrides;
use PHPRegex\Tests\Support\TemporaryProject;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Yaml\Yaml;

final class SecurityCommandTest extends TestCase
{
    use TemporaryProject;

    #[Test]
    public function test_command_reports_security_conflicts(): void
    {
        $path = dirname(__DIR__, 4).'/Fixtures/Symfony/security_access_control.yaml';

        $command = new SecurityCommand(
            new SecurityConfigExtractor(),
            new SecurityAccessControlAnalyzer(Regex::create()),
            new SecurityFirewallAnalyzer(Regex::create()),
            new SecurityConfigLocator(),
            new SecurityAccessSuggestionBuilder(),
            null,
            'high',
        );

        $tester = new CommandTester($command);
        $status = $tester->execute(['--config' => [$path]]);

        $this->assertSame(1, $status);
        $this->assertStringContainsString('1 shadowed rules detected.', (string) $tester->getDisplay());
        $this->assertStringContainsString('1 firewall regex patterns exceed the ReDoS threshold.', (string) $tester->getDisplay());
    }

    #[Test]
    public function test_command_reads_the_recipe_layout_past_the_dev_firewall(): void
    {
        $path = dirname(__DIR__, 4).'/Fixtures/Symfony/security_recipe_layout.yaml';

        $command = new SecurityCommand(
            new SecurityConfigExtractor(),
            new SecurityAccessControlAnalyzer(Regex::create()),
            new SecurityFirewallAnalyzer(Regex::create()),
            new SecurityConfigLocator(),
            new SecurityAccessSuggestionBuilder(),
            null,
            'high',
        );

        $tester = new CommandTester($command);
        $status = $tester->execute(['--config' => [$path]]);
        $display = (string) $tester->getDisplay();

        $this->assertSame(1, $status, $display);
        $this->assertMatchesRegularExpression('/Rules\s*:\s*2\b/', $display);
        $this->assertMatchesRegularExpression('/Firewalls\s*:\s*3\b/', $display);
        $this->assertStringContainsString('api', $display);
    }

    #[Test]
    public function test_command_passes_a_configuration_with_no_security_entries(): void
    {
        $command = new SecurityCommand(
            new SecurityConfigExtractor(),
            new SecurityAccessControlAnalyzer(Regex::create()),
            new SecurityFirewallAnalyzer(Regex::create()),
            new SecurityConfigLocator(),
            new SecurityAccessSuggestionBuilder(),
            null,
            'high',
        );

        $tester = new CommandTester($command);
        $status = $tester->execute(['--config' => [dirname(__DIR__, 4).'/Fixtures/Symfony/routes_only.yaml']], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]);
        $display = (string) $tester->getDisplay();

        $this->assertSame(0, $status);
        $this->assertStringContainsString('No security configuration entries found.', $display);
        $this->assertStringContainsString('If PHPRegex helps, a GitHub star is appreciated', $display);
        $this->assertStringContainsString('by Younes ENNAJI', $display);

        $tester->execute(['--config' => [dirname(__DIR__, 4).'/Fixtures/Symfony/routes_only.yaml']]);
        $this->assertStringNotContainsString('GitHub star', $tester->getDisplay());
        $this->assertStringNotContainsString('by Younes ENNAJI', $tester->getDisplay());
    }

    /**
     * The flow sequence a line scanner read as no rule at all: the second
     * rule is shadowed by the first.
     */
    #[Test]
    public function test_command_reads_an_access_control_written_as_a_flow_sequence(): void
    {
        $path = $this->makeProject([
            'security.yaml' => "security:\n    access_control: [{ path: ^/admin, roles: ROLE_ADMIN }, { path: ^/admin/public, roles: PUBLIC_ACCESS }]\n",
        ]).'/security.yaml';

        $tester = new CommandTester(self::command());
        $status = $tester->execute(['--config' => [$path]]);
        $display = $tester->getDisplay();

        $this->assertSame(Command::FAILURE, $status, $display);
        $this->assertStringContainsString('1 shadowed rules detected.', $display);
    }

    /**
     * The first rule takes the login route only (its route becomes the
     * "_route" attribute of its request matcher): the admin rule after it
     * still applies to every other path under /admin.
     */
    #[Test]
    public function test_command_reports_no_shadow_behind_a_rule_for_one_route(): void
    {
        $path = $this->makeProject([
            'security.yaml' => "security:\n    access_control:\n        - { route: app_login, roles: PUBLIC_ACCESS }\n        - { path: ^/admin, roles: ROLE_ADMIN }\n",
        ]).'/security.yaml';

        $tester = new CommandTester(self::command());
        $status = $tester->execute(['--config' => [$path]]);
        $display = $tester->getDisplay();

        $this->assertSame(Command::SUCCESS, $status, $display);
        $this->assertStringNotContainsString('shadowed rules detected', $display);
    }

    /**
     * Symfony compiles '{(?x)^/admin  # back office}s': the comment runs to
     * the end of the path, and the rule takes every path under /admin. A
     * path PCRE refuses is left out, the others still compared.
     */
    #[Test]
    public function test_command_reads_a_path_ending_on_a_comment_and_leaves_out_one_pcre_refuses(): void
    {
        $this->assertFalse(EngineProbe::compiles('{^/(shop}s'));
        $this->assertSame(1, preg_match('{(?x)^/admin  # back office}s', '/admin/login'));

        $path = $this->makeProject([
            'security.yaml' => "security:\n    access_control:\n        - { path: '^/(shop', roles: PUBLIC_ACCESS }\n        - { path: '(?x)^/admin  # back office', roles: ROLE_ADMIN }\n        - { path: ^/admin/login, roles: PUBLIC_ACCESS }\n",
        ]).'/security.yaml';

        $tester = new CommandTester(self::command());
        $status = $tester->execute(['--config' => [$path]]);
        $display = $tester->getDisplay();

        $this->assertSame(Command::FAILURE, $status, $display);
        $this->assertStringContainsString('1 shadowed rules detected.', $display);
        $this->assertStringContainsString('1 access_control rules skipped', $display);
    }

    #[Test]
    public function test_command_refuses_a_named_file_that_is_no_yaml(): void
    {
        $path = $this->makeProject(['security.php' => "<?php\n"]).'/security.php';

        $tester = new CommandTester(self::command());
        $status = $tester->execute(['--config' => [$path]]);

        $this->assertSame(Command::INVALID, $status);
        $this->assertStringContainsString('Only YAML files can be read with --config', $tester->getDisplay());
    }

    #[Test]
    public function test_command_refuses_a_named_file_without_symfony_yaml(): void
    {
        SecurityConfigFunctionOverrides::$missingClasses = [Yaml::class];
        $path = $this->makeProject(['security.yaml' => "security:\n    access_control: [{ path: ^/admin }]\n"]).'/security.yaml';

        $tester = new CommandTester(self::command());
        $status = $tester->execute(['--config' => [$path]]);

        $this->assertSame(Command::INVALID, $status);
        $this->assertStringContainsString('needs symfony/yaml', $tester->getDisplay());
    }

    #[Test]
    public function test_command_refuses_a_project_with_no_security_configuration(): void
    {
        $this->enterProject();

        $tester = new CommandTester(self::command());
        $status = $tester->execute([]);

        $this->assertSame(Command::INVALID, $status);
        $this->assertStringContainsString('No security configuration found', $tester->getDisplay());
    }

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
        $this->assertMatchesRegularExpression('/WARN\s+1 pairs of access_control rules could not be compared: #1 \(\S*security\.yaml:3\) with #2 \(\S*security\.yaml:4\)\./', $display);
        $this->assertMatchesRegularExpression('/WARN\s+No access_control conflicts detected, but not every rule could be compared\./', $display);
        $this->assertStringNotContainsString('PASS', $display);
        $this->assertStringNotContainsString('Skipped pair', $display);

        $tester->execute(['--config' => [$path], '--skip-firewalls' => true], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]);
        $this->assertMatchesRegularExpression('/Skipped pair #1 \(\S*security\.yaml:3\) with #2 \(\S*security\.yaml:4\)\s*:\s*Backreferences, /', $tester->getDisplay());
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
        $this->assertMatchesRegularExpression('/FAIL\s+#1 \(\S*security\.yaml:3\) matches no path/', $display);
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

    #[After]
    protected function restoreYaml(): void
    {
        SecurityConfigFunctionOverrides::reset();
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
