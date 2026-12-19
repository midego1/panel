// Why files were not all attached to an Ask AI message: nothing in the drop was an image, the
// message is full, or an image could not be read. null when every image went in.
export type AttachNote = 'only-images' | 'limit' | 'unreadable' | null;

// Adds the images among `files` to `attached`, up to `max` in all, and skips the rest. `read`
// shrinks one image to what a model reads. Resolves to the note to show, the last one that applies.
export async function attachImages(
    files: Iterable<File>,
    attached: string[],
    max: number,
    read: (file: File) => Promise<string>,
): Promise<AttachNote> {
    const dropped = Array.from(files);
    let note: AttachNote = null;

    if (dropped.length > 0 && !dropped.some((f) => f.type.startsWith('image/')))
        note = 'only-images';

    for (const file of dropped) {
        if (!file.type.startsWith('image/')) continue;
        if (attached.length >= max) {
            note = 'limit';
            break;
        }
        try {
            attached.push(await read(file));
        } catch {
            note = 'unreadable';
        }
    }

    return note;
}
