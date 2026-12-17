import { ref } from 'vue';
import { carriesFiles, dragDepth } from '@/lib/fileDrag';

// A drop zone for files: `over` is true while a drag with files is above it, however many
// children it crosses. Hand the handlers to the zone's root element.
export function useFileDrop(onFiles: (files: File[]) => void) {
    const over = ref(false);
    const depth = dragDepth();

    function onDragenter(event: DragEvent): void {
        if (!carriesFiles(event.dataTransfer?.types)) return;
        event.preventDefault();
        depth.enter();
        over.value = true;
    }

    function onDragover(event: DragEvent): void {
        if (!carriesFiles(event.dataTransfer?.types)) return;
        event.preventDefault();
        if (event.dataTransfer) event.dataTransfer.dropEffect = 'copy';
        over.value = true;
    }

    function onDragleave(event: DragEvent): void {
        if (!carriesFiles(event.dataTransfer?.types)) return;
        over.value = depth.leave();
    }

    function onDrop(event: DragEvent): void {
        depth.reset();
        over.value = false;
        if (!carriesFiles(event.dataTransfer?.types)) return;
        event.preventDefault();
        onFiles(Array.from(event.dataTransfer?.files ?? []));
    }

    return { over, onDragenter, onDragover, onDragleave, onDrop };
}
