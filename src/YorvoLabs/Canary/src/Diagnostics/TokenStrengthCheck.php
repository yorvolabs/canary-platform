<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Diagnostics;

use YorvoLabs\Canary\Auth\TokenScope;
use YorvoLabs\Canary\Configuration\Options;
use YorvoLabs\Canary\Contract\DiagnosticsInterface;

/**
 * Fails when a configured token looks hand-made rather than random (see
 * ScopedToken::looksWeak()). Names the scopes only, never the tokens.
 */
final class TokenStrengthCheck implements DiagnosticsInterface
{
    public function __construct(private readonly Options $options) {}

    public function getName(): string
    {
        return 'token_strength';
    }

    public function execute(): DiagnosticsResult
    {
        $weak = [];
        foreach (TokenScope::cases() as $scope) {
            foreach ($this->options->getTokens($scope) as $token) {
                if ($token->looksWeak()) {
                    $weak[] = $scope->value;
                    break;
                }
            }
        }

        if ($weak === []) {
            return DiagnosticsResult::pass($this->getName(), 'Configured tokens look random');
        }

        return DiagnosticsResult::fail(
            $this->getName(),
            sprintf(
                'Token for scope %s looks hand-made, not random: replace it with a generated token',
                implode(', ', $weak),
            ),
            ['scopes' => $weak],
        );
    }
}
