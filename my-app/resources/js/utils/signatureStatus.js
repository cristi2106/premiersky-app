// Contract e-signature lifecycle (contracts.signature_status) → label + Badge variant.
export const signatureStatusLabel = (status) =>
    ({
        draft: 'Not sent',
        sent: 'Sent',
        viewed: 'Viewed',
        signed: 'Signed',
        expired: 'Expired',
        cancelled: 'Link cancelled',
    })[status] ?? status;

export const signatureStatusVariant = (status) =>
    ({
        draft: 'neutral',
        sent: 'info',
        viewed: 'warning',
        signed: 'success',
        expired: 'danger',
        cancelled: 'neutral',
    })[status] ?? 'neutral';
