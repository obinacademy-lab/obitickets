-- 057: the mobile app's comment features (12/03). Nothing existing changes. Safe to run twice.
--
--  comment_dislikes  a private dislike on a comment. It is never counted out loud; it only tells the person's own screen that they
--                    disliked it. A person has a like OR a dislike on a comment, never both (the API removes the other one).
--  comment_mentions  who was tagged (@Name) in a comment. The comment text itself keeps the plain "@Name", so the website shows it
--                    as ordinary text; this table is what lets the app highlight the tag, open the profile and notify the person.

CREATE TABLE IF NOT EXISTS comment_dislikes (
  comment_id BIGINT NOT NULL,
  user_id INT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (comment_id, user_id),
  KEY idx_dislike_user (user_id),
  FOREIGN KEY (comment_id) REFERENCES post_comments(id) ON DELETE CASCADE,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS comment_mentions (
  comment_id BIGINT NOT NULL,
  user_id INT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (comment_id, user_id),
  KEY idx_mention_user (user_id),
  FOREIGN KEY (comment_id) REFERENCES post_comments(id) ON DELETE CASCADE,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
