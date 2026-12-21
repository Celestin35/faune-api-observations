<script setup lang="ts">
defineProps<{
  label: string
  autocomplete: 'current-password' | 'new-password'
  minimum?: number
  generate?: boolean
}>()
const emit = defineEmits<{ generated: [password: string] }>()
const password = defineModel<string>({ required: true })
const shown = ref(false)
const id = useId()

function generatePassword() {
  const random = crypto.getRandomValues(new Uint8Array(24))
  const generated = btoa(String.fromCharCode(...random)).replaceAll('+', '-').replaceAll('/', '_')
  password.value = generated
  shown.value = true
  emit('generated', generated)
}
</script>

<template>
  <div class="password-field">
    <label :for="id">{{ label }}</label>
    <div class="password-input">
      <input :id="id" v-model="password" :type="shown ? 'text' : 'password'" :autocomplete="autocomplete"
        :minlength="minimum" maxlength="128" required spellcheck="false">
      <button type="button" class="secondary" :aria-controls="id" @click="shown = !shown">
        {{ shown ? 'Masquer' : 'Afficher' }}
      </button>
    </div>
    <button v-if="generate" type="button" class="secondary" @click="generatePassword">Générer un mot de passe</button>
  </div>
</template>
