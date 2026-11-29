-- The NetWork XXIII central login (Ory Hydra at login.networkxxiii.de) as a third
-- provider next to Google and Twitch. It adds a way in and replaces nothing.

ALTER TABLE user_identity DROP CONSTRAINT user_identity_provider_check;
ALTER TABLE user_identity ADD CONSTRAINT user_identity_provider_check
    CHECK (provider IN ('google', 'twitch', 'networkxxiii'));
