export const ContentType = {
    InstagramFeed: 'instagram_feed',
    InstagramStory: 'instagram_story',
    InstagramReel: 'instagram_reel',
    LinkedInPost: 'linkedin_post',
    LinkedInPagePost: 'linkedin_page_post',
    ZernioLinkedInPagePost: 'zernio_linkedin_page_post', // tantra:
    UnipileLinkedInPost: 'unipile_linkedin_post', // tantra:
    LinkedInPoll: 'linkedin_poll', // tantra:
    LinkedInPagePoll: 'linkedin_page_poll', // tantra:
    LinkedInComment: 'linkedin_comment',
    FacebookPost: 'facebook_post',
    FacebookReel: 'facebook_reel',
    FacebookStory: 'facebook_story',
    TikTokVideo: 'tiktok_video',
    TikTokPhoto: 'tiktok_photo',
    YouTubeShort: 'youtube_short',
    YouTubeVideo: 'youtube_video', // tantra:
    XPost: 'x_post',
    XPoll: 'x_poll',
    ThreadsPost: 'threads_post',
    ThreadsGhostPost: 'threads_ghost_post',
    PinterestPin: 'pinterest_pin',
    PinterestVideoPin: 'pinterest_video_pin',
    PinterestCarousel: 'pinterest_carousel',
    BlueskyPost: 'bluesky_post',
    MastodonPost: 'mastodon_post',
    TelegramPost: 'telegram_post',
    DiscordMessage: 'discord_message',
    GoogleBusinessPost: 'google_business_post',
    SnapchatStory: 'snapchat_story', // tantra:
    SnapchatSpotlight: 'snapchat_spotlight', // tantra:
    WhatsAppMessage: 'whatsapp_message', // tantra:
    SlackMessage: 'slack_message', // tantra:
    RedditPost: 'reddit_post', // tantra:
} as const;

export type ContentTypeValue = (typeof ContentType)[keyof typeof ContentType];

/** Content types published without a caption: the composer hides the text, it is not deleted. */
export const CAPTIONLESS_CONTENT_TYPES: ReadonlySet<string> = new Set([
    ContentType.FacebookStory,
    ContentType.InstagramStory,
    ContentType.SnapchatStory, // tantra:
]);

/** Content types that carry no media, with why a card holding media cannot switch to one (`maxMediaCount()` 0 on the server). */
export const MEDIALESS_CONTENT_TYPE_REASONS: Readonly<Record<string, string>> =
    {
        [ContentType.ThreadsGhostPost]:
            'posts.form.threads.ghost_post_attachments',
        [ContentType.XPoll]: 'posts.form.x.poll.attachments',
        [ContentType.LinkedInComment]: 'posts.form.thread.comment_attachments',
        [ContentType.LinkedInPoll]: 'posts.form.x.poll.attachments', // tantra:
        [ContentType.LinkedInPagePoll]: 'posts.form.x.poll.attachments', // tantra:
    };

/** Content types that carry no media: the composer hides the media tray. */
export const MEDIALESS_CONTENT_TYPES: ReadonlySet<string> = new Set(
    Object.keys(MEDIALESS_CONTENT_TYPE_REASONS),
);
