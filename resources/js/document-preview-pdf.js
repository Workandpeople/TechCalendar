import { getDocument, GlobalWorkerOptions } from 'pdfjs-dist/legacy/build/pdf.mjs';
import workerUrl from 'pdfjs-dist/legacy/build/pdf.worker.mjs?worker&url';

GlobalWorkerOptions.workerSrc = workerUrl;

export async function renderPdfPreview(url, title, container, signal, singleTransfer = false) {
    const owner = container.ownerDocument;
    // Stream small PDFs in one GET. Keep large or unknown-size files on demand.
    const loading = getDocument({ url, rangeChunkSize: 1024 * 1024, disableRange: singleTransfer,
        disableStream: !singleTransfer, disableAutoFetch: !singleTransfer, enableXfa: false,
        disableWorkerRendering: true, useWasm: false, canvasMaxAreaInBytes: 32_000_000 });
    let task;
    const stop = () => {
        task?.cancel();
        void loading.destroy().catch(() => {});
    };
    signal.addEventListener('abort', stop, { once: true });
    if (signal.aborted) { stop(); return; }
    const document = await loading.promise;
    if (signal.aborted) return;

    const device = owner.defaultView?.navigator;
    const lowPower = (device?.deviceMemory ?? 8) <= 4 || (device?.hardwareConcurrency ?? 8) <= 4;
    const pixelBudget = lowPower ? 1_600_000 : 4_000_000;
    const panel = owner.createElement('div');
    panel.className = 'gc-document-preview-pdf';
    const canvas = owner.createElement('canvas');
    canvas.setAttribute('role', 'img');
    const navigation = owner.createElement('div');
    navigation.className = 'gc-document-preview-pdf-navigation';
    const button = label => {
        const element = owner.createElement('button');
        element.type = 'button';
        element.className = 'gc-btn-secondary';
        element.textContent = label;
        return element;
    };
    const previous = button('Précédente');
    const next = button('Suivante');
    const count = owner.createElement('span');
    count.setAttribute('role', 'status');
    navigation.append(previous, count, next);
    navigation.hidden = document.numPages < 2;
    panel.append(navigation, canvas);
    container.replaceChildren(panel);
    let pageNumber = 1;
    const render = async number => {
        previous.disabled = next.disabled = true;
        const pdfPage = await document.getPage(number);
        if (signal.aborted) return;
        try {
            const base = pdfPage.getViewport({ scale: 1 });
            const width = Math.max(1, panel.clientWidth || 640);
            const density = Math.min(owner.defaultView?.devicePixelRatio || 1, lowPower ? 1.25 : 2);
            const scale = Math.min(width * density / base.width, Math.sqrt(pixelBudget / (base.width * base.height)),
                4096 / Math.max(base.width, base.height));
            const viewport = pdfPage.getViewport({ scale });
            canvas.width = Math.ceil(viewport.width);
            canvas.height = Math.ceil(viewport.height);
            task = pdfPage.render({ canvas, viewport, annotationMode: 0 });
            await task.promise;
            pageNumber = number;
            canvas.setAttribute('aria-label', `${title} · page ${number}`);
            count.textContent = `${number} / ${document.numPages}`;
        } finally {
            task = null;
            pdfPage.cleanup();
            previous.disabled = pageNumber <= 1;
            next.disabled = pageNumber >= document.numPages;
        }
    };
    const change = number => { void render(number).catch(() => {
        if (!signal.aborted) count.textContent = 'Cette page ne peut pas être affichée.';
    }); };
    previous.addEventListener('click', () => change(pageNumber - 1));
    next.addEventListener('click', () => change(pageNumber + 1));
    await render(1);
}
