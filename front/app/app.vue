<script setup lang="ts">
const { user } = useAuth()
</script>

<template>
  <div>
    <header class="topbar">
      <NuxtLink class="brand" :to="user ? '/dashboard' : '/login'">Observations</NuxtLink>
      <nav v-if="user" aria-label="Navigation principale">
        <template v-if="!user.must_change_password">
          <NuxtLink to="/dashboard">Tableau de bord</NuxtLink>
          <NuxtLink to="/exploration">Explorer</NuxtLink>
          <NuxtLink to="/recherches">Recherches</NuxtLink>
          <NuxtLink to="/surveillances">Surveillances</NuxtLink>
          <NuxtLink to="/imports">Imports</NuxtLink>
          <NuxtLink v-if="user.role === 'admin'" to="/administration">Administration</NuxtLink>
        </template>
        <NuxtLink to="/compte">Mon compte</NuxtLink>
      </nav>
    </header>
    <main><NuxtPage /></main>
  </div>
</template>
