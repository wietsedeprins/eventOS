<script setup lang="ts">
import { ref } from 'vue'
import { roleLabel } from '@eventos/web-core'
import { UiAlert, UiButton, UiInput, UiModal, UiSelect, useAsync, useToast } from '@eventos/web-ui'
import { api } from '../../../api'

const props = defineProps<{ org: string }>()
const emit = defineEmits<{ invited: [] }>()
const open = defineModel<boolean>('open', { default: false })
const toast = useToast()
const form = ref({ email: '', role: 'staff' })
const roles = ['organization_admin', 'event_manager', 'staff'].map((key) => ({ value: key, label: roleLabel(key) }))

const invite = useAsync(async () => {
  await api.post(`/organizations/${props.org}/invitations`, form.value)
  toast.success(`Uitnodiging verstuurd naar ${form.value.email}.`)
  form.value = { email: '', role: 'staff' }
  open.value = false
  emit('invited')
})
</script>

<template>
  <UiModal v-model:open="open" title="Medewerker uitnodigen" description="De uitnodiging is 7 dagen geldig.">
    <form id="invite" class="space-y-4" novalidate @submit.prevent="invite.run()">
      <UiAlert v-if="invite.message.value" tone="danger">{{ invite.message.value }}</UiAlert>
      <UiInput v-model="form.email" label="E-mailadres" type="email" required autofocus :error="invite.field('email')" />
      <UiSelect v-model="form.role" label="Rol" :options="roles" required :error="invite.field('role')" />
      <p class="text-xs text-slate-500">
        Organisatiebeheerders beheren alles, eventmanagers beheren alle evenementen, medewerkers zien enkel hun toegewezen evenementen.
      </p>
    </form>
    <template #footer>
      <UiButton variant="secondary" @click="open = false">Annuleren</UiButton>
      <UiButton type="submit" form="invite" icon="mail" :loading="invite.loading.value">Uitnodiging versturen</UiButton>
    </template>
  </UiModal>
</template>
