<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Doctor;

use Packman\Attributes\Internal;
use Packman\Doctor\Contracts\DoctorCheck;
use Packman\Doctor\Data\DoctorContext;
use Packman\Doctor\Data\DoctorFinding;
use Symfony\Component\Process\ExecutableFinder;
use Vaulter\EditorPro\Exchange\Configuration\ExchangeOptions;

/**
 * Verifies that the Node.js binary and `@vaulter/editor-pro-docx` CLI script are available.
 */
#[Internal]
final readonly class DocxRuntimeCheck implements DoctorCheck
{
    public function __construct(private ExchangeOptions $options) {}

    public function key(): string
    {
        return 'exchange.docx_runtime';
    }

    public function title(): string
    {
        return 'DOCX exchange runtime';
    }

    /** @return list<DoctorFinding> */
    public function run(DoctorContext $context): array
    {
        $nodeBinary = $this->options->nodeBinary;
        $cliPath = $this->options->cliPath;

        $resolvedNode = (is_file($nodeBinary) && is_executable($nodeBinary))
            ? $nodeBinary
            : new ExecutableFinder()->find($nodeBinary);
        $cliExists = $cliPath !== '' && is_file($cliPath) && is_readable($cliPath);

        $evidence = [
            'node_binary' => $nodeBinary,
            'node_resolved' => $resolvedNode,
            'cli_path' => $cliPath,
            'cli_readable' => $cliExists,
        ];

        $findings = [];
        if ($resolvedNode === null) {
            $findings[] = DoctorFinding::error(
                code: 'exchange.node_binary_missing',
                message: sprintf('Configured Node.js binary "%s" cannot be found or executed.', $nodeBinary),
                remediation: 'install Node.js >=26.13.1 or set VAULTER_DOCX_NODE_BIN to an executable binary path',
                evidence: $evidence,
            );
        }
        if (! $cliExists) {
            $findings[] = DoctorFinding::error(
                code: 'exchange.cli_path_missing',
                message: sprintf('Configured DOCX CLI entrypoint "%s" does not exist or is unreadable.', $cliPath),
                remediation: 'install and build @vaulter/editor-pro-docx or set VAULTER_DOCX_CLI_PATH',
                evidence: $evidence,
            );
        }

        if ($findings !== []) {
            return $findings;
        }

        return [
            DoctorFinding::ok(
                code: 'exchange.docx_runtime_ok',
                message: 'The Node.js binary and DOCX CLI entrypoint are available.',
                evidence: $evidence,
            ),
        ];
    }
}
