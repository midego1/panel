import { ref } from 'vue';
import { carriesFiles, dragDepth, onlyNonImages } from '@/lib/fileDrag';

// A drop zone for files: `over` is true while a drag with files is above it, however many
// children it crosses. Hand the handlers to the zone's root element. `refused` is true while the
// drag holds only files this zone can't take (when `imagesOnly`); dropping them does nothing.
export function useFileDrop(
    onFiles: (files: File[]) => void,
    options: { imagesOnly?: boolean } = {},
) {
    const over = ref(false);
    const refused = ref(false);
    const depth = dragDepth();

    function onDragenter(event: DragEvent): void {
        if (!carriesFiles(event.dataTransfer?.types)) return;
        event.preventDefault();
        depth.enter();
        over.value = true;
        refused.value =
            !!options.imagesOnly && onlyNonImages(event.dataTransfer?.items);
    }

    function onDragover(event: DragEvent): void {
        if (!carriesFiles(event.dataTransfer?.types)) return;
        event.preventDefault();
        if (event.dataTransfer)
            event.dataTransfer.dropEffect = refused.value ? 'none' : 'copy';
        over.value = true;
    }

    function onDragleave(event: DragEvent): void {
        if (!carriesFiles(event.dataTransfer?.types)) return;
        over.value = depth.leave();
        if (!over.value) refused.value = false;
    }

    function onDrop(event: DragEvent): void {
        depth.reset();
        over.value = false;
        refused.value = false;
        if (!carriesFiles(event.dataTransfer?.types)) return;
        event.preventDefault();
        onFiles(Array.from(event.dataTransfer?.files ?? []));
    }

    return { over, refused, onDragenter, onDragover, onDragleave, onDrop };
}
