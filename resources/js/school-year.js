function numericYear(value) {
    if (value === null || value === undefined || String(value).trim() === '') return null;
    const year = Number(value);
    return Number.isSafeInteger(year) ? year : null;
}

export function displaySchoolYear(value) {
    const year = numericYear(value);
    return year === null ? '' : year + 1;
}

export function internalSchoolYear(value) {
    const year = numericYear(value);
    return year === null ? '' : year - 1;
}
