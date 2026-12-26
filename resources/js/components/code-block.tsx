import type { CSSProperties } from 'react';
import go from 'react-syntax-highlighter/dist/esm/languages/prism/go';
import json from 'react-syntax-highlighter/dist/esm/languages/prism/json';
import php from 'react-syntax-highlighter/dist/esm/languages/prism/php';
import rust from 'react-syntax-highlighter/dist/esm/languages/prism/rust';
import SyntaxHighlighter from 'react-syntax-highlighter/dist/esm/prism-light';

// Keep the bundle limited to JSON and the supported stack frame languages.
SyntaxHighlighter.registerLanguage('go', go);
SyntaxHighlighter.registerLanguage('rust', rust);
SyntaxHighlighter.registerLanguage('json', json);
SyntaxHighlighter.registerLanguage('php', php);

export type CodeLanguage = 'json' | 'php' | 'go' | 'rust' | 'text';

export function CodeBlock({
    language,
    style,
    customStyle,
    wrapLines = true,
    wrapLongLines = true,
    showLineNumbers,
    startingLineNumber,
    lineProps,
    children,
}: {
    language: CodeLanguage;
    style: Record<string, CSSProperties>;
    customStyle?: CSSProperties;
    wrapLines?: boolean;
    wrapLongLines?: boolean;
    showLineNumbers?: boolean;
    startingLineNumber?: number;
    lineProps?: (lineNumber: number) => Record<string, unknown>;
    children: string;
}) {
    return (
        <SyntaxHighlighter
            language={language}
            style={style}
            customStyle={customStyle}
            wrapLines={wrapLines}
            wrapLongLines={wrapLongLines}
            showLineNumbers={showLineNumbers}
            startingLineNumber={startingLineNumber}
            lineProps={lineProps}
        >
            {children}
        </SyntaxHighlighter>
    );
}
