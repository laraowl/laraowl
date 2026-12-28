// Restrict summaries and exports to detection metadata. Request values stay in the request view.
function text(value: unknown) {
    return typeof value === 'string' && value.trim() ? value.trim() : undefined;
}

function score(value: unknown) {
    return typeof value === 'number' && Number.isFinite(value)
        ? value
        : undefined;
}

const labels: Record<string, string> = {
    sqli: 'SQL injection',
    xss: 'Cross-site scripting',
    lfi_rfi: 'File inclusion',
    scanner_agent: 'Scanner user agent',
    scanner: 'Path scanning',
    path_traversal: 'Path traversal',
    command_injection: 'Command injection',
};

export function securityDetails(payload: Record<string, unknown>) {
    const threats = Array.isArray(payload._security_threats)
        ? payload._security_threats.flatMap((item) => {
              const type = text(item?.type);

              if (!type) {
                  return [];
              }

              return [
                  {
                      name: Object.hasOwn(labels, type)
                          ? labels[type]
                          : type.replaceAll('_', ' '),
                      source: text(item.source),
                      field: text(item.field),
                  },
              ];
          })
        : [];
    const reasons = Array.isArray(payload._security_reasons)
        ? payload._security_reasons.filter(
              (item): item is string => !!text(item),
          )
        : [];

    const scan = threats.some((item) => item.name === 'Path scanning');

    if (scan && !reasons.length) {
        reasons.push(
            'This source was flagged for probing missing paths. Review repeated requests and their response codes before taking action.',
        );
    }

    return {
        risk: text(payload._security_risk),
        confidence: text(payload._security_confidence),
        impact:
            text(payload._security_impact)?.replaceAll('_', ' ') ??
            (scan ? 'No confirmed compromise' : undefined),
        score: score(payload._security_score),
        reputation: score(payload._security_reputation),
        recommendation:
            text(payload._security_recommendation) ??
            (scan
                ? 'Inspect unexpected 2xx responses, verify access controls and check rate limits before restricting traffic.'
                : undefined),
        route: text(payload.route_path),
        field: threats[0]?.field,
        threats,
        reasons,
    };
}
