<script setup lang="ts">
import GuestLayout from '@/Layouts/GuestLayout.vue';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Checkbox } from '@/Components/ui/checkbox';
import InputError from '@/Components/InputError.vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';

defineProps<{
    canResetPassword?: boolean;
    status?: string;
    ssoEnabled?: boolean;
    ssoPassword?: boolean;
}>();

const page = usePage();

const form = useForm({
    email: '',
    password: '',
    remember: false,
});

const submit = () => {
    form.post(route('login'), {
        onFinish: () => {
            form.reset('password');
        },
    });
};
</script>

<template>
    <GuestLayout>
        <Head title="Masuk" />

        <div class="mb-8">
            <h2 class="text-2xl font-bold text-gray-900">Masuk</h2>
            <p class="mt-1 text-sm text-gray-500">Masukkan kredensial Anda untuk melanjutkan</p>
        </div>

        <div v-if="status" class="mb-4 rounded-md bg-green-50 border border-green-200 p-3 text-sm text-green-800">
            {{ status }}
        </div>

        <!-- A plain link: the SSO redirect leaves the app, so it cannot be an Inertia visit. -->
        <Button v-if="ssoEnabled" as-child variant="outline" class="mb-5 w-full">
            <a :href="route('sso.redirect')">Masuk dengan SSO BPS</a>
        </Button>

        <form @submit.prevent="submit" class="space-y-5">
            <div class="space-y-1.5">
                <Label for="email">{{ ssoPassword ? 'Username SSO BPS atau email' : 'Email' }}</Label>
                <Input
                    id="email"
                    type="text"
                    v-model="form.email"
                    required
                    autofocus
                    autocomplete="username"
                    :placeholder="ssoPassword ? 'username atau nama@bps.go.id' : 'nama@bps.go.id'"
                />
                <InputError :message="form.errors.email ?? page.props.errors.email" />
            </div>

            <div class="space-y-1.5">
                <div class="flex items-center justify-between">
                    <Label for="password">{{ ssoPassword ? 'Kata sandi SSO BPS' : 'Kata sandi Kinetik' }}</Label>
                    <Link
                        v-if="canResetPassword"
                        :href="route('password.request')"
                        class="text-xs text-[#1B4B8A] underline-offset-4 hover:underline"
                    >
                        Lupa kata sandi?
                    </Link>
                </div>
                <Input
                    id="password"
                    type="password"
                    v-model="form.password"
                    required
                    autocomplete="current-password"
                    placeholder="••••••••"
                />
                <InputError :message="form.errors.password" />
            </div>

            <div class="flex items-center gap-2">
                <Checkbox id="remember" v-model="form.remember" />
                <Label for="remember" class="text-sm font-normal text-gray-600 cursor-pointer">Ingat saya</Label>
            </div>

            <Button
                type="submit"
                class="w-full"
                :disabled="form.processing"
            >
                {{ form.processing ? 'Memproses...' : 'Masuk' }}
            </Button>
        </form>
    </GuestLayout>
</template>
