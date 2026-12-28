export function userMetadata(
    displayName: string,
    email?: string | null,
    id?: string | number | null,
) {
    const identifier = String(id ?? '');

    return [
        email && email !== displayName ? email : '',
        identifier && identifier !== displayName ? `ID: ${identifier}` : '',
    ]
        .filter(Boolean)
        .join(' · ');
}
