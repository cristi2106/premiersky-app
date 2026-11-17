// Shrinks a chosen photo in the browser before it's uploaded.
//
// Why: an iPhone photo is often 5-10 MB (and HEIC), which is slow over
// mobile data and over the server's PHP upload limit (it can be as low as
// 2 MB on shared hosting). Safari decodes HEIC natively, so drawing it to a
// canvas here also converts it to a plain JPEG the server's GD can read —
// no HEIC support is needed server-side. The browser applies the photo's
// EXIF rotation when drawing, so the result is upright.
//
// The server still resizes to its own final sizes (see ImageProcessor);
// this only needs to be comfortably larger than those.

const MAX_SIDE = 2000;
const QUALITY = 0.85;

const loadImage = (file) =>
    new Promise((resolve, reject) => {
        const url = URL.createObjectURL(file);
        const image = new Image();

        image.onload = () => {
            URL.revokeObjectURL(url);
            resolve(image);
        };
        image.onerror = () => {
            URL.revokeObjectURL(url);
            reject(new Error('decode'));
        };
        image.src = url;
    });

/**
 * @param {File} file
 * @returns {Promise<File>} a JPEG File (longest side <= 2000px)
 * @throws {Error} with a user-readable message if the browser can't read it
 */
export async function prepareImage(file) {
    let image;

    try {
        image = await loadImage(file);
    } catch {
        throw new Error(
            'This browser can\'t read that photo (HEIC photos only work in Safari). Choose a JPG, PNG or WEBP instead.'
        );
    }

    const scale = Math.min(1, MAX_SIDE / Math.max(image.naturalWidth, image.naturalHeight));
    const width = Math.max(1, Math.round(image.naturalWidth * scale));
    const height = Math.max(1, Math.round(image.naturalHeight * scale));

    const canvas = document.createElement('canvas');
    canvas.width = width;
    canvas.height = height;

    const context = canvas.getContext('2d');
    // JPEG has no transparency — flatten PNG/WebP onto white.
    context.fillStyle = '#fff';
    context.fillRect(0, 0, width, height);
    context.drawImage(image, 0, 0, width, height);

    const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', QUALITY));

    if (!blob) {
        throw new Error('The photo couldn\'t be prepared. Try a different one.');
    }

    const name = file.name.replace(/\.[^.]+$/, '') || 'photo';

    return new File([blob], `${name}.jpg`, { type: 'image/jpeg' });
}
