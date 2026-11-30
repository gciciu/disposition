<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useToast } from 'vue-toastification'
import { mdiCogOutline, mdiEmailFastOutline, mdiFileDocumentOutline } from '@mdi/js'
import SectionMain from '@/components/SectionMain.vue'
import CardBox from '@/components/CardBox.vue'
import FormField from '@/components/FormField.vue'
import FormControl from '@/components/FormControl.vue'
import FormCheckRadioGroup from '@/components/FormCheckRadioGroup.vue'
import BaseButton from '@/components/BaseButton.vue'
import BaseButtons from '@/components/BaseButtons.vue'
import LayoutAuthenticated from '@/layouts/LayoutAuthenticated.vue'
import SectionTitleLineWithButton from '@/components/SectionTitleLineWithButton.vue'
import { useAuthStore } from '@/stores/auth.js'
import api, { showApiError } from '@/api.js'

const { t } = useI18n()
const toast = useToast()
const authStore = useAuthStore()

const form = reactive({
  pdfReportRecipientEmail: '',
  confirmationEmailMode: 'test',
  confirmationEmailTestRecipient: '',
})

const emailTestForm = reactive({
  to: '',
})

const loading = ref(false)
const saving = ref(false)
const sending = ref(false)
const sendingConfirmation = ref(false)
const lastResult = ref(null)

const confirmationModeOptions = computed(() => ({
  test: t('settings.confirmationEmailModeTest'),
  client: t('settings.confirmationEmailModeClient'),
}))

const loadSettings = async () => {
  loading.value = true
  try {
    const { data } = await api.get('/api/admin/settings')
    form.pdfReportRecipientEmail = data.settings?.pdfReportRecipientEmail ?? ''
    form.confirmationEmailMode =
      data.settings?.confirmationEmailMode === 'client' ? 'client' : 'test'
    form.confirmationEmailTestRecipient = data.settings?.confirmationEmailTestRecipient ?? ''
  } catch (e) {
    showApiError(toast, e, t('settings.loadFailed'))
  } finally {
    loading.value = false
  }
}

const submit = async () => {
  saving.value = true
  try {
    const { data } = await api.put('/api/admin/settings', {
      pdfReportRecipientEmail: form.pdfReportRecipientEmail.trim() || null,
      confirmationEmailMode: form.confirmationEmailMode === 'client' ? 'client' : 'test',
      confirmationEmailTestRecipient: form.confirmationEmailTestRecipient.trim() || null,
    })
    form.pdfReportRecipientEmail = data.settings?.pdfReportRecipientEmail ?? ''
    form.confirmationEmailMode =
      data.settings?.confirmationEmailMode === 'client' ? 'client' : 'test'
    form.confirmationEmailTestRecipient = data.settings?.confirmationEmailTestRecipient ?? ''
    toast.success(t('settings.saved'))
  } catch (e) {
    showApiError(toast, e, t('settings.saveFailed'))
  } finally {
    saving.value = false
  }
}

const recipientPayload = () => ({
  to: emailTestForm.to.trim() || undefined,
})

const applyResult = (data, successKey) => {
  lastResult.value = data
  if (data.discarded) {
    toast.warning(t('emailTest.discarded'))
  } else {
    toast.success(t(successKey, { to: data.to }))
  }
}

const sendTest = async () => {
  sending.value = true
  lastResult.value = null

  try {
    const { data } = await api.post('/api/admin/email/test', recipientPayload())
    applyResult(data, 'emailTest.sent')
  } catch (e) {
    showApiError(toast, e, t('emailTest.failed'))
  } finally {
    sending.value = false
  }
}

const sendConfirmation = async () => {
  sendingConfirmation.value = true
  lastResult.value = null

  try {
    const { data } = await api.post('/api/admin/email/test-confirmation', recipientPayload())
    applyResult(data, 'emailTest.confirmationSent')
  } catch (e) {
    showApiError(toast, e, t('emailTest.confirmationFailed'))
  } finally {
    sendingConfirmation.value = false
  }
}

onMounted(() => {
  if (!emailTestForm.to && authStore.user?.email) {
    emailTestForm.to = authStore.user.email
  }
  void loadSettings()
})
</script>

<template>
  <LayoutAuthenticated>
    <SectionMain>
      <SectionTitleLineWithButton :icon="mdiCogOutline" :title="t('settings.title')" main />

      <CardBox v-if="!loading" is-form @submit.prevent="submit">
        <p class="mb-6 text-sm text-gray-500 dark:text-slate-400">
          {{ t('settings.description') }}
        </p>

        <FormField
          :label="t('settings.pdfReportRecipientEmail')"
          :help="t('settings.pdfReportRecipientEmailHelp')"
        >
          <FormControl
            v-model="form.pdfReportRecipientEmail"
            type="email"
            :placeholder="t('settings.pdfReportRecipientEmailPlaceholder')"
          />
        </FormField>

        <FormField
          :label="t('settings.confirmationEmailMode')"
          :help="t('settings.confirmationEmailModeHelp')"
        >
          <FormCheckRadioGroup
            v-model="form.confirmationEmailMode"
            name="confirmation-email-mode"
            type="radio"
            :options="confirmationModeOptions"
          />
        </FormField>

        <FormField
          v-if="form.confirmationEmailMode === 'test'"
          :label="t('settings.confirmationEmailTestRecipient')"
          :help="t('settings.confirmationEmailTestRecipientHelp')"
        >
          <FormControl
            v-model="form.confirmationEmailTestRecipient"
            type="email"
            :placeholder="t('settings.confirmationEmailTestRecipientPlaceholder')"
          />
        </FormField>

        <template #footer>
          <BaseButtons>
            <BaseButton
              type="submit"
              color="info"
              :label="saving ? t('settings.saving') : t('settings.save')"
              :disabled="saving"
            />
          </BaseButtons>
        </template>
      </CardBox>

      <CardBox class="mt-6">
        <h3 class="mb-2 text-base font-semibold">{{ t('emailTest.title') }}</h3>
        <p class="mb-6 text-sm text-gray-500 dark:text-slate-400">
          {{ t('emailTest.description') }}
        </p>

        <FormField :label="t('emailTest.to')" :help="t('emailTest.toHelp')">
          <FormControl
            v-model="emailTestForm.to"
            type="email"
            :placeholder="t('emailTest.toPlaceholder')"
            required
          />
        </FormField>

        <BaseButtons class="mt-6">
          <BaseButton
            type="button"
            color="info"
            :label="sending ? t('emailTest.sending') : t('emailTest.send')"
            :icon="mdiEmailFastOutline"
            :disabled="sending || sendingConfirmation"
            @click="sendTest"
          />
          <BaseButton
            type="button"
            color="success"
            :label="
              sendingConfirmation
                ? t('emailTest.confirmationSending')
                : t('emailTest.sendConfirmation')
            "
            :icon="mdiFileDocumentOutline"
            :disabled="sending || sendingConfirmation"
            @click="sendConfirmation"
          />
        </BaseButtons>

        <p class="mt-4 text-xs text-gray-400 dark:text-slate-500">
          {{ t('emailTest.confirmationHelp') }}
        </p>
      </CardBox>

      <CardBox v-if="lastResult" class="mt-6">
        <p class="text-sm font-medium">{{ t('emailTest.lastResult') }}</p>
        <p class="mt-2 text-sm text-gray-600 dark:text-slate-300">
          {{ lastResult.message }}
        </p>
        <p class="mt-1 text-xs text-gray-400 dark:text-slate-500">
          {{ t('emailTest.to') }}: {{ lastResult.to }}
        </p>
        <p
          v-if="lastResult.filename"
          class="mt-1 text-xs text-gray-400 dark:text-slate-500"
        >
          {{ t('emailTest.attachment') }}: {{ lastResult.filename }}
        </p>
      </CardBox>
    </SectionMain>
  </LayoutAuthenticated>
</template>
