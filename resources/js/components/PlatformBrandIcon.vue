<script setup lang="ts">
import {
    IconBrandBluesky,
    IconBrandDiscord,
    IconBrandFacebook,
    IconBrandGoogleFilled,
    IconBrandInstagram,
    IconBrandLinkedin,
    IconBrandMastodon,
    IconBrandPinterest,
    IconBrandReddit,
    IconBrandSlack,
    IconBrandSnapchat,
    IconBrandTelegram,
    IconBrandThreads,
    IconBrandTiktok,
    IconBrandWhatsapp,
    IconBrandX,
    IconBrandYoutubeFilled,
} from '@tabler/icons-vue';
import { computed } from 'vue';

const props = withDefaults(
    defineProps<{
        platform: string;
        colored?: boolean;
        inverse?: boolean;
    }>(),
    { colored: false, inverse: false },
);

const BRAND_COLORS: Record<string, string> = {
    linkedin: 'text-[#0A66C2]',
    'linkedin-page': 'text-[#0A66C2]',
    'zernio-linkedin-page': 'text-[#0A66C2]', // tantra:
    'unipile-linkedin': 'text-[#0A66C2]', // tantra:
    instagram: 'text-[#E1306C]',
    'instagram-facebook': 'text-[#E1306C]',
    facebook: 'text-[#1877F2]',
    youtube: 'text-[#FF0000]',
    pinterest: 'text-[#E60023]',
    bluesky: 'text-[#1185FE]',
    mastodon: 'text-[#6364FF]',
    telegram: 'text-[#26A5E4]',
    discord: 'text-[#5865F2]',
    google_business: 'text-[#4285F4]',
    snapchat: 'text-[#F5C400]', // tantra: Snapchat yellow, darkened to read on white
    whatsapp: 'text-[#25D366]', // tantra:
    slack: 'text-[#4A154B]', // tantra:
    reddit: 'text-[#FF4500]', // tantra:
};

const icons = {
    linkedin: IconBrandLinkedin,
    'linkedin-page': IconBrandLinkedin,
    'zernio-linkedin-page': IconBrandLinkedin, // tantra:
    'unipile-linkedin': IconBrandLinkedin, // tantra:
    x: IconBrandX,
    tiktok: IconBrandTiktok,
    youtube: IconBrandYoutubeFilled,
    facebook: IconBrandFacebook,
    instagram: IconBrandInstagram,
    'instagram-facebook': IconBrandInstagram,
    threads: IconBrandThreads,
    pinterest: IconBrandPinterest,
    bluesky: IconBrandBluesky,
    mastodon: IconBrandMastodon,
    telegram: IconBrandTelegram,
    discord: IconBrandDiscord,
    google_business: IconBrandGoogleFilled,
    snapchat: IconBrandSnapchat, // tantra:
    whatsapp: IconBrandWhatsapp, // tantra:
    slack: IconBrandSlack, // tantra:
    reddit: IconBrandReddit, // tantra:
} as const;

const icon = computed(() => icons[props.platform as keyof typeof icons]);
</script>

<template>
    <component
        :is="icon"
        v-if="icon"
        :class="[
            'size-4.5',
            inverse
                ? 'text-white'
                : colored
                  ? (BRAND_COLORS[platform] ?? 'text-foreground')
                  : 'text-muted-foreground',
        ]"
    />
</template>
