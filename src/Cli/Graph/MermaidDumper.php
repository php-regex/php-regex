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

namespace PHPRegex\Cli\Graph;

use PHPRegex\Automata\Model\Nfa;
use PHPRegex\Automata\Model\NfaState;

/**
 * @internal
 */
final class MermaidDumper
{
    public function dump(Nfa $nfa): string
    {
        $output = "stateDiagram-v2\n";
        $output .= "    direction LR\n";
        $output .= "    [*] --> {$nfa->startState}\n";

        // Define nodes (states)
        foreach ($nfa->states as $id => $state) {
            if ($state->isAccepting) {
                // Mermaid specific syntax for final states (using styles or notes usually)
                // Standard stateDiagram doesn't have "double circle" exactly, but we can mark it
                $output .= "    {$id} : State {$id}\n";
                $output .= "    note right of {$id}\n      Final\n    end note\n";
            }
        }

        // Define transitions
        foreach ($nfa->states as $id => $state) {
            $this->dumpTransitions($id, $state, $output, $nfa->maxCodePoint > 255);
        }

        return $output;
    }

    private function dumpTransitions(int $sourceId, NfaState $state, string &$output, bool $unicode): void
    {
        foreach ($state->epsilonTransitions as $targetId) {
            $output .= "    {$sourceId} --> {$targetId} : ε\n";
        }

        $transitionsByTarget = [];
        foreach ($state->transitions as $transition) {
            $transitionsByTarget[$transition->target][] = $transition->charSet;
        }

        foreach ($transitionsByTarget as $targetId => $charSets) {
            $labels = [];
            foreach ($charSets as $charSet) {
                $labels[] = CharSetLabel::render($charSet, $unicode);
            }
            $label = implode(', ', $labels);
            // A ";" ends the statement inside a label: Mermaid draws its
            // entity code #59; as ";". A ":" ends the label for Mermaid 11,
            // which refuses the line, and is written #58;. "#" and "%" are
            // written as entity codes too, so that no "#name;" reads as an
            // entity and no "%%{" as a directive.
            $label = strtr($label, ['#' => '#35;', '%' => '#37;', ':' => '#58;', ';' => '#59;']);

            $output .= "    {$sourceId} --> {$targetId} : {$label}\n";
        }
    }
}
