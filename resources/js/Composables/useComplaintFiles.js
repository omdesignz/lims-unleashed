import { usePage } from '@inertiajs/vue3'
import { computed } from 'vue'
import { complaintFileError, complaintFileHint } from '@/Support/complaints.mjs'

export function useComplaintFiles(form) {
    const page = usePage()
    return {
        fileError: computed(() => complaintFileError(form?.attachment_files ?? [], page.props.complaintUploads)),
        fileHint: computed(() => complaintFileHint(page.props.complaintUploads)),
    }
}
